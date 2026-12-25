<?php

declare(strict_types=1);

use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Http\Client\CircuitBreakingClient;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Events\CircuitOpened;
use PsrComponents\Http\Client\Events\RetryScheduled;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Exceptions\ResponseError;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Internal\Http2\ErrorCode;
use PsrComponents\Http\Client\Internal\Http2\Frame;
use PsrComponents\Http\Client\Internal\Http2\Frames;
use PsrComponents\Http\Client\Internal\Http2\FrameType;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\RetryingClient;
use PsrComponents\Http\Client\Tests\Fixtures\UnsizedStream;
use PsrComponents\Http\Client\Tests\Support\H2;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Request;

afterEach(fn() => TestServer::stopAll());

function recovering(mixed ...$options): Client
{
    return new Client(...['http2' => Http2::PriorKnowledge] + $options);
}

function freshH2(string ...$bodies): array
{
    return [Reply::h2(H2::settings()), ...array_map(static fn(int $i, string $body): Reply => Reply::h2(H2::response(2 * $i + 1, 200, [], $body)), array_keys($bodies), $bodies)];
}

function bodiesSeen(TestServer $server): array
{
    $seen = [];

    foreach ($server->requests() as $connection) {
        foreach ($connection as $request) {
            $seen[] = $request['data'];
        }
    }

    sort($seen);

    return $seen;
}

it('retries the streams a GOAWAY left unprocessed on another connection', function (): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), Reply::h2(''), Reply::h2(''), Reply::h2(H2::goaway(1, ErrorCode::NoError) . H2::response(1, 200, [], 'one'))],
        freshH2('retried', 'retried'),
        freshH2('retried'),
    ]);
    $responses = Client::concurrently(recovering(), ['a' => new Request('POST', $server->uri('/a'), [], 'a'), 'b' => new Request('POST', $server->uri('/b'), [], 'b'), 'c' => new Request('POST', $server->uri('/c'), [], 'c')]);

    expect(array_map(static fn($response): string => (string) $response->getBody(), $responses->responses))->toEqual(['a' => 'one', 'b' => 'retried', 'c' => 'retried'])
        ->and(bodiesSeen($server))->toBe(['a', 'b', 'b', 'c', 'c']);
});

it('retries a refused stream once', function (): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), Reply::h2(H2::rst(1, ErrorCode::RefusedStream))],
        freshH2('second'),
    ]);

    expect((string) recovering()->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe('second');
});

it('gives up on a request refused twice, or whose body cannot be sent again', function (string $body, int $attempts): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), Reply::h2(H2::rst(1, ErrorCode::RefusedStream))],
        [Reply::h2(H2::settings()), Reply::h2(H2::rst(1, ErrorCode::RefusedStream))],
    ]);

    try {
        $stream = $body === 'pipe' ? new UnsizedStream('once') : new HttpFactory()->createStream($body);
        recovering()->sendRequest(new Request('POST', $server->uri(), [], $stream));
        $this->fail('no error');
    } catch (NetworkError $error) {
        expect([$error->failure, $error->sent])->toBe([NetworkFailure::Closed, false])
            ->and($error->getMessage())->toContain('REFUSED_STREAM')
            ->and($server->frames())->toHaveCount($attempts);
    }
})->with([
    'refused twice' => ['body', 2],
    'a body that cannot be read again' => ['pipe', 1],
]);

it('sends a refused foreign pipe reporting no bytes again only on a method without a body', function (string $method, bool $resent): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), Reply::h2(H2::rst(1, ErrorCode::RefusedStream))],
        [Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200))],
    ]);

    try {
        $outcome = recovering()->sendRequest(new Request($method, $server->uri(), [], new UnsizedStream('', 0)))->getStatusCode();
    } catch (NetworkError $error) {
        $outcome = $error->failure;
    }

    expect($outcome)->toBe($resent ? 200 : NetworkFailure::Closed)
        ->and($server->frames())->toHaveCount($resent ? 2 : 1);
})->with([
    'GET' => ['GET', true],
    'HEAD' => ['HEAD', true],
    'OPTIONS' => ['OPTIONS', true],
    'TRACE' => ['TRACE', true],
    'DELETE' => ['DELETE', false],
    'POST' => ['POST', false],
]);

it('names the GOAWAY code when it cannot retry the request', function (): void {
    $server = TestServer::start([[Reply::h2(H2::settings()), Reply::h2(H2::encode(new Frame(FrameType::Goaway, 0, 0, pack('NN', 0, 0x77))))]]);

    try {
        recovering()->sendRequest(new Request('POST', $server->uri(), [], new UnsizedStream('once')));
        $this->fail('no error');
    } catch (NetworkError $error) {
        expect([$error->failure, $error->sent])->toBe([NetworkFailure::Closed, false])
            ->and($error->getMessage())->toContain('error code 0x77')->toContain('GOAWAY');
    }
});

it('does not send a request again when the server refuses a stream it had begun to answer', function (string $begun): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), Reply::h2($begun . H2::rst(1, ErrorCode::RefusedStream))],
        freshH2('again'),
    ]);

    try {
        recovering()->sendRequest(new Request('GET', $server->uri()));
        $this->fail('no error');
    } catch (NetworkError $error) {
        expect([$error->failure, $error->sent])->toBe([NetworkFailure::Closed, true])
            ->and($error->getMessage())->toContain('the server reset the HTTP/2 stream with REFUSED_STREAM after it had begun to answer, so sending the request again may repeat its effect')
            ->and($server->frames())->toHaveCount(1);
    }
})->with([
    'an informational response' => [fn(): string => H2::headers(1, [[':status', '103']])],
    'the response head' => [fn(): string => H2::headers(1, [[':status', '200']])],
    'the response head and part of the body' => [fn(): string => H2::headers(1, [[':status', '200']]) . H2::data(1, 'part', false)],
]);

it('does not send a request again when a GOAWAY abandons a stream the server had begun to answer', function (): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), Reply::h2(H2::headers(1, [[':status', '200']]) . H2::goaway(0, ErrorCode::NoError))],
        freshH2('again'),
    ]);

    try {
        recovering()->sendRequest(new Request('GET', $server->uri()));
        $this->fail('no error');
    } catch (NetworkError $error) {
        expect([$error->failure, $error->sent])->toBe([NetworkFailure::Closed, true])
            ->and($error->getMessage())->toContain('the server closed the HTTP/2 connection with NO_ERROR (GOAWAY) and abandoned this request after it had begun to answer, so sending the request again may repeat its effect')
            ->and($server->frames())->toHaveCount(1);
    }
});

it('reports any other reset as a sent request', function (): void {
    $server = TestServer::start([[Reply::h2(H2::settings()), Reply::h2(H2::rst(1, ErrorCode::InternalError))]]);

    try {
        recovering()->sendRequest(new Request('GET', $server->uri()));
        $this->fail('no error');
    } catch (NetworkError $error) {
        expect([$error->failure, $error->sent])->toBe([NetworkFailure::Closed, true])->and($error->getMessage())->toContain('INTERNAL_ERROR');
    }
});

it('fails the other streams of a connection that breaks the protocol, and opens a new one for later requests', function (): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), Reply::h2(''), Reply::h2(H2::encode(new Frame(FrameType::Headers, Frame::END_HEADERS | Frame::END_STREAM, 1, "\x80")))],
        freshH2('later'),
    ]);
    $client = recovering();
    $responses = Client::concurrently($client, ['bad' => new Request('GET', $server->uri('/bad')), 'sibling' => new Request('GET', $server->uri('/sibling'))]);

    expect($responses->failures['bad'])->toBeInstanceOf(ResponseError::class)
        ->and([$responses->failures['sibling']->failure, $responses->failures['sibling']->sent])->toBe([NetworkFailure::Closed, true])
        ->and(array_map(static fn(Frame $frame): ErrorCode|int => Frames::parseGoaway($frame)[1], array_values(array_filter($server->frames()[0], static fn(Frame $frame): bool => $frame->type === FrameType::Goaway))))->toBe([ErrorCode::CompressionError])
        ->and((string) $client->sendRequest(new Request('GET', $server->uri('/later')))->getBody())->toBe('later');
});

it('retries a repeatable request once when a reused connection turns out dead', function (string $method, bool $retried): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'first')), Reply::h2('')->thenClose()],
        freshH2('again'),
    ]);
    $client = recovering();
    $client->sendRequest(new Request('GET', $server->uri('/first')));
    $send = static fn() => $client->sendRequest(new Request($method, $server->uri('/second'), [], $method === 'POST' ? 'body' : ''));

    if ($retried) {
        expect((string) $send()->getBody())->toBe('again');
    } else {
        expect($send)->toThrow(NetworkError::class, 'closed');
    }
})->with([['GET', true], ['POST', false]]);

it('does not retry a request whose response had begun when a reused connection died', function (): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'first')), Reply::h2(H2::headers(3, [[':status', '200']]))->thenClose()],
        freshH2('again'),
    ]);
    $client = recovering();
    $client->sendRequest(new Request('GET', $server->uri('/first')));

    try {
        $client->sendRequest(new Request('GET', $server->uri('/second')));
        $this->fail('no error');
    } catch (NetworkError $error) {
        expect([$error->failure, $error->sent])->toBe([NetworkFailure::Closed, true])
            ->and($server->frames())->toHaveCount(1);
    }
});

it('counts a request retried after GOAWAY as one attempt', function (): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), Reply::h2(H2::goaway(0, ErrorCode::NoError))],
        freshH2('ok'),
    ]);
    $events = new class implements EventDispatcherInterface {
        public array $seen = [];

        public function dispatch(object $event): object
        {
            $this->seen[] = $event::class;

            return $event;
        }
    };

    expect((string) new RetryingClient(recovering(), 3, dispatcher: $events)->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe('ok')
        ->and($events->seen)->not->toContain(RetryScheduled::class);
});

it('keeps the circuit closed when a GOAWAY retries many streams successfully', function (): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), ...array_fill(0, 9, Reply::h2('')), Reply::h2(H2::goaway(0, ErrorCode::NoError))],
        freshH2(...array_fill(0, 10, 'ok')),
        ...array_fill(0, 9, freshH2('ok')),
    ]);
    $events = new class implements EventDispatcherInterface {
        public array $seen = [];

        public function dispatch(object $event): object
        {
            $this->seen[] = $event::class;

            return $event;
        }
    };
    $responses = Client::concurrently(new CircuitBreakingClient(recovering(), dispatcher: $events), array_map(static fn(int $i): Request => new Request('GET', $server->uri('/' . $i)), range(1, 10)));

    expect(count($responses->responses))->toBe(10)
        ->and($events->seen)->not->toContain(CircuitOpened::class);
});

it('retries the streams a GOAWAY left unprocessed over one new connection', function (): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), ...array_fill(0, 5, Reply::h2('')), Reply::h2(H2::goaway(0))],
        freshH2(...array_fill(0, 6, 'retried')),
    ]);
    $responses = Client::concurrently(recovering(), array_map(static fn(int $i): Request => new Request('GET', $server->uri('/' . $i)), range(1, 6)));

    expect(count($responses->responses))->toBe(6)
        ->and($server->accepted())->toBe(2);
});
