<?php

declare(strict_types=1);

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\BatchFailed;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Responses;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;

afterEach(fn() => TestServer::stopAll());

function at(string $path): Request
{
    return new Request('GET', 'https://api.example.com' . $path);
}

function answering(): FakeClient
{
    $fake = new FakeClient();
    $fake->respond('GET https://api.example.com/fail*', fn() => throw new NetworkError(at('/fail'), NetworkFailure::Connect, false, 'the connection was refused'));
    $fake->respond('*', fn(RequestInterface $request): Response => new Response(200, [], $request->getUri()->getPath()));

    return $fake;
}

function waitedOk(int $micros): Reply
{
    return Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")->delayed($micros);
}

it('returns every response keyed and ordered like the requests', function (): void {
    $responses = Client::concurrently(answering(), ['b' => at('/b'), 'a' => at('/a'), 7 => at('/seven')]);

    expect(array_keys($responses->responses))->toBe(['b', 'a', 7])
        ->and(array_map(fn(ResponseInterface $response): string => (string) $response->getBody(), $responses->responses))->toBe(['b' => '/b', 'a' => '/a', 7 => '/seven'])
        ->and($responses->failures)->toBe([]);
});

it('records a failed request without stopping the others', function (): void {
    $responses = Client::concurrently(answering(), ['ok' => at('/ok'), 'bad' => at('/fail'), 'fine' => at('/fine')]);

    expect(array_keys($responses->responses))->toBe(['ok', 'fine'])
        ->and(array_keys($responses->failures))->toBe(['bad'])
        ->and($responses->failures['bad'])->toBeInstanceOf(NetworkError::class);
});

it('throws BatchFailed when any request failed', function (): void {
    $one = Client::concurrently(answering(), ['ok' => at('/ok'), 'a' => at('/fail'), 'c' => at('/c')]);
    $two = Client::concurrently(answering(), ['a' => at('/fail'), 'b' => at('/fail-too'), 'c' => at('/c')]);

    expect(fn() => $one->throwIfAnyFailed())->toThrow(BatchFailed::class, '1 of 3 requests failed: a: GET https://api.example.com/fail failed: the connection was refused')
        ->and(fn() => $two->throwIfAnyFailed())->toThrow(BatchFailed::class, ', and 1 more. Read BatchFailed::$failures for each one.');

    try {
        $two->throwIfAnyFailed();
    } catch (BatchFailed $failed) {
        expect(array_keys($failed->failures))->toBe(['a', 'b'])
            ->and($failed->getPrevious())->toBe($two->failures['a']);
    }
});

it('does nothing when no request failed', function (): void {
    $responses = Client::concurrently(answering(), [at('/a')]);
    $responses->throwIfAnyFailed();

    expect($responses->responses)->toHaveCount(1);
});

it('returns an empty collection for no requests', function (): void {
    $responses = Client::concurrently(answering(), []);

    expect($responses->responses)->toBe([])->and($responses->failures)->toBe([]);
});

it('pulls requests from a generator only as slots free up', function (): void {
    $log = [];
    $requests = (function () use (&$log): Generator {
        foreach (['a', 'b', 'c'] as $name) {
            $log[] = 'yield ' . $name;

            yield $name => at('/' . $name);
        }
    })();
    $fake = new FakeClient();
    $fake->respond('*', function (RequestInterface $request) use (&$log): Response {
        $log[] = 'send ' . $request->getUri()->getPath();

        return new Response(200);
    });
    $responses = Client::concurrently($fake, $requests, limit: 2);

    expect($log)->toBe(['yield a', 'send /a', 'yield b', 'send /b', 'yield c', 'send /c'])
        ->and(array_keys($responses->responses))->toBe(['a', 'b', 'c']);
});

it('waits for a free slot before pulling the next request', function (): void {
    $server = TestServer::start([[waitedOk(150_000)], [waitedOk(150_000)], [waitedOk(150_000)]]);
    $log = [];
    $start = hrtime(true);
    $requests = (function () use (&$log, $server, $start): Generator {
        foreach (['a', 'b', 'c'] as $name) {
            $log[$name] = (float) (hrtime(true) - $start) / 1e9;

            yield $name => new Request('GET', $server->uri('/' . $name));
        }
    })();
    $responses = Client::concurrently(new Client(), $requests, limit: 2);

    expect($responses->responses)->toHaveCount(3)
        ->and($log['b'])->toBeLessThan(0.1)
        ->and($log['c'])->toBeGreaterThanOrEqual(0.15);
});

it('lets the requests in flight finish before a failing generator throws', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(200));
    $requests = (function (): Generator {
        yield 'a' => at('/a');
        yield 'b' => at('/b');

        throw new RuntimeException('the source of requests broke');
    })();

    expect(fn() => Client::concurrently($fake, $requests))->toThrow(RuntimeException::class, 'the source of requests broke')
        ->and(count($fake->sent()))->toBe(2);
});

it('rejects requests it cannot send', function (iterable $requests, string $message): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(200));

    expect(fn() => Client::concurrently($fake, $requests))->toThrow(InvalidOption::class, $message)
        ->and(count($fake->sent()))->toBe(1);
})->with([
    'not a request' => [fn(): array => ['a' => at('/a'), 'x' => 'GET /x'], 'The requests option must hold only requests; item x is string. Pass an iterable of RequestInterface objects.'],
    'a key twice' => [fn(): Generator => (function (): Generator {
        yield 'a' => at('/a');
        yield 'a' => at('/again');
    })(), 'The requests option has the key a twice. Give each request its own key.'],
]);

it('rejects a limit out of range', function (int $limit): void {
    expect(fn() => Client::concurrently(answering(), [], limit: $limit))
        ->toThrow(InvalidOption::class, sprintf('The limit option must be from 1 to 512; got %d. Pass how many requests may be in flight at once, such as 10.', $limit));
})->with([0, 513]);

it('stops the batch on an exception that is not a client exception', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', fn() => throw new LogicException('a bug in a listener'));

    expect(fn() => Client::concurrently($fake, [at('/a'), at('/b')]))->toThrow(LogicException::class, 'a bug in a listener')
        ->and(count($fake->sent()))->toBe(1);
});

it('closes the connections of requests it abandons', function (): void {
    $server = TestServer::start([[waitedOk(1_000_000)], [waitedOk(0)], [waitedOk(0)]]);
    $client = new Client();
    $stack = new class ($client) implements ClientInterface {
        public function __construct(private readonly ClientInterface $client) {}

        #[Override]
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $response = $this->client->sendRequest($request);

            if ($request->getUri()->getPath() === '/broken') {
                throw new LogicException('a bug after the response');
            }

            return $response;
        }
    };
    $start = hrtime(true);

    expect(fn() => Client::concurrently($stack, ['slow' => new Request('GET', $server->uri('/slow')), 'broken' => new Request('GET', $server->uri('/broken'))]))
        ->toThrow(LogicException::class, 'a bug after the response')
        ->and((float) (hrtime(true) - $start) / 1e9)->toBeLessThan(0.5)
        ->and((string) $client->sendRequest(new Request('GET', $server->uri('/after')))->getBody())->toBe('ok')
        ->and(count($server->connections()))->toBe(3);
});

it('refuses a client that suspends Fibers itself', function (): void {
    $client = new class implements ClientInterface {
        #[Override]
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            Fiber::suspend();

            return new Response(200);
        }
    };

    expect(fn() => Client::concurrently($client, [at('/a')]))->toThrow(InvalidOption::class, 'which suspends Fibers itself, so Client::concurrently() can\'t drive it');
});

it('runs a batch inside a batch', function (): void {
    $inner = answering();
    $outer = new FakeClient();
    $outer->respond('*', fn(RequestInterface $request): Response => new Response(200, [], (string) count(Client::concurrently($inner, [at('/x'), at('/y')])->responses)));
    $responses = Client::concurrently($outer, [at('/a'), at('/b')]);

    expect(array_map(fn(ResponseInterface $response): string => (string) $response->getBody(), $responses->responses))->toBe(['2', '2']);
});

it('runs a batch of real requests inside a batch', function (): void {
    $server = TestServer::start([[waitedOk(100_000)], [waitedOk(100_000)], [waitedOk(100_000)], [waitedOk(100_000)]]);
    $client = new Client();
    $outer = new FakeClient();
    $outer->respond('*', fn(): Response => new Response(200, [], (string) count(Client::concurrently($client, [new Request('GET', $server->uri('/x')), new Request('GET', $server->uri('/y'))])->responses)));
    $start = hrtime(true);
    $responses = Client::concurrently($outer, [at('/a'), at('/b')]);

    expect(array_map(fn(ResponseInterface $response): string => (string) $response->getBody(), $responses->responses))->toBe(['2', '2'])
        ->and((float) (hrtime(true) - $start) / 1e9)->toBeLessThan(0.3);
});

it('overlaps real requests', function (int $limit, float $atLeast, float $under): void {
    $server = TestServer::start([[waitedOk(200_000)], [waitedOk(200_000)], [waitedOk(200_000)]]);
    $start = hrtime(true);
    $responses = Client::concurrently(new Client(), array_fill(0, 3, new Request('GET', $server->uri())), limit: $limit);
    $elapsed = (float) (hrtime(true) - $start) / 1e9;

    expect($responses->responses)->toHaveCount(3)
        ->and($elapsed)->toBeGreaterThanOrEqual($atLeast)->toBeLessThan($under);
})->with([
    'all at once' => [10, 0.2, 0.45],
    'one at a time' => [1, 0.6, 2.0],
]);

it('sends through a client that blocks, one request at a time', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', fn(RequestInterface $request): Response => new Response(200, [], $request->getUri()->getPath()));
    $responses = Client::concurrently($fake, [at('/1'), at('/2'), at('/3')]);

    expect(array_map(fn(RequestInterface $request): string => $request->getUri()->getPath(), $fake->sent()))->toBe(['/1', '/2', '/3'])
        ->and($responses)->toBeInstanceOf(Responses::class);
});

it('abandons a batch inside a batch that stops', function (): void {
    $server = TestServer::start([[waitedOk(1_000_000)], [waitedOk(1_000_000)], [waitedOk(0)]]);
    $client = new Client();
    $outer = new FakeClient();
    $outer->respond('GET https://api.example.com/inner', fn(): Response => new Response(200, [], (string) count(Client::concurrently($client, [new Request('GET', $server->uri('/x')), new Request('GET', $server->uri('/y'))])->responses)));
    $outer->respond('GET https://api.example.com/broken', function (): never {
        Psr\Http\Client\ClientInterface::class;
        PsrComponents\Http\Client\Internal\Io\Loop::running()->sleep(0.05);

        throw new LogicException('a bug in the outer batch');
    });
    $start = hrtime(true);

    expect(fn() => Client::concurrently($outer, [at('/inner'), at('/broken')]))->toThrow(LogicException::class, 'a bug in the outer batch')
        ->and((float) (hrtime(true) - $start) / 1e9)->toBeLessThan(0.5)
        ->and((string) $client->sendRequest(new Request('GET', $server->uri('/after')))->getBody())->toBe('ok');
});
