<?php

declare(strict_types=1);

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Internal\Http2\ErrorCode;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\H2;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Message\Request;

afterEach(fn() => TestServer::stopAll());

function sharedClient(mixed ...$options): Client
{
    return new Client(...['tls' => new Tls(caFile: Certificates::authority()['caFile'])] + $options);
}

function answers(int ...$streams): array
{
    return array_map(static fn(int $stream): Reply => Reply::h2(H2::response($stream, 200, [], (string) $stream)), $streams);
}

it('sends a batch to a new origin over one HTTP/2 connection', function (): void {
    $server = TestServer::start([[Reply::h2(H2::settings()), ...answers(...range(1, 39, 2))]], tls: true, alpn: ['h2', 'http/1.1']);
    $requests = array_map(static fn(int $i): Request => new Request('GET', $server->uri('/' . $i)), range(1, 20));
    $responses = Client::concurrently(sharedClient(connectionsPerOrigin: 6), $requests, 20);

    expect(count($responses->responses))->toBe(20)
        ->and($server->frames())->toHaveCount(1)
        ->and(array_column($server->requests()[0], 'stream'))->toBe(range(1, 39, 2));
});

it('keeps to the stream limit the server announced', function (): void {
    $server = TestServer::start([[Reply::h2(H2::settings([3 => 2])), ...array_map(static fn(Reply $reply): Reply => $reply->delayed(100_000), answers(...range(1, 13, 2)))]], tls: true, alpn: ['h2', 'http/1.1']);
    $client = sharedClient(connectionsPerOrigin: 1);
    $client->sendRequest(new Request('GET', $server->uri('/warm')));
    $start = hrtime(true);
    $responses = Client::concurrently($client, array_map(static fn(int $i): Request => new Request('GET', $server->uri('/' . $i)), range(1, 6)));

    expect(count($responses->responses))->toBe(6)
        ->and((float) (hrtime(true) - $start) / 1e9)->toBeGreaterThan(0.29)->toBeLessThan(0.45)
        ->and($server->frames())->toHaveCount(1);
});

it('opens another connection under the cap when the first is full', function (): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings([3 => 2])), ...array_map(static fn(Reply $reply): Reply => $reply->delayed(150_000), answers(1, 3, 5, 7, 9, 11, 13))],
        [Reply::h2(H2::settings()), ...array_map(static fn(Reply $reply): Reply => $reply->delayed(150_000), answers(1, 3, 5, 7, 9, 11, 13))],
    ], tls: true, alpn: ['h2', 'http/1.1']);
    $client = sharedClient(connectionsPerOrigin: 2);
    $client->sendRequest(new Request('GET', $server->uri('/warm')));
    $start = hrtime(true);
    $responses = Client::concurrently($client, array_map(static fn(int $i): Request => new Request('GET', $server->uri('/' . $i)), range(1, 6)));

    expect(count($responses->responses))->toBe(6)
        ->and((float) (hrtime(true) - $start) / 1e9)->toBeLessThan(0.28)
        ->and($server->frames())->toHaveCount(2);
});

it('lets waiting requests in once the server raises its stream limit', function (): void {
    $server = TestServer::start([[
        Reply::h2(H2::settings([3 => 0])),
        Reply::h2(H2::settings([3 => 2]))->afterData(0)->delayed(150_000),
        Reply::h2(H2::response(1, 200, [], 'slow'))->delayed(300_000),
        ...answers(3, 5, 7, 9),
    ]], tls: true, alpn: ['h2', 'http/1.1']);
    $client = sharedClient(connectionsPerOrigin: 1);
    $late = new class ($client) implements ClientInterface {
        public array $finished = [];

        public function __construct(private readonly ClientInterface $client) {}

        #[Override]
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            if ($request->getUri()->getPath() !== '/slow') {
                Loop::running()->sleep(0.05);
            }

            $response = $this->client->sendRequest($request);
            $this->finished[] = $request->getUri()->getPath();

            return $response;
        }
    };
    $responses = Client::concurrently($late, ['slow' => new Request('GET', $server->uri('/slow')), ...array_map(static fn(int $i): Request => new Request('GET', $server->uri('/' . $i)), range(1, 4))]);

    expect(count($responses->responses))->toBe(5)
        ->and($late->finished[0])->not->toBe('/slow')
        ->and($server->frames())->toHaveCount(1);
});

it('fails requests that wait past their timeout for a stream', function (): void {
    $server = TestServer::start([[Reply::h2(H2::settings([3 => 0])), ...answers(1)]], tls: true, alpn: ['h2', 'http/1.1']);
    $client = sharedClient(connectionsPerOrigin: 1, timeout: 0.3);
    $client->sendRequest(new Request('GET', $server->uri('/warm')));
    $responses = Client::concurrently($client, [new Request('GET', $server->uri('/a')), new Request('GET', $server->uri('/b'))]);

    expect(array_map(static fn(NetworkError $error): array => [$error->failure, $error->sent], $responses->failures))->toBe([[NetworkFailure::Timeout, false], [NetworkFailure::Timeout, false]]);
});

it('waits for one handshake to learn an origin speaks HTTP/1.1, then opens up to the cap', function (): void {
    $ok = Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
    $server = TestServer::start(array_fill(0, 4, array_fill(0, 8, $ok)), tls: true, alpn: ['http/1.1']);
    $client = sharedClient(connectionsPerOrigin: 4);
    $batch = static fn(): int => count(Client::concurrently($client, array_map(static fn(int $i): Request => new Request('GET', $server->uri('/' . $i)), range(1, 4)))->responses);

    expect($batch())->toBe(4)
        ->and($batch())->toBe(4)
        ->and(count($server->connections()))->toBe(4);
});

it('fails every request waiting on a first connection that fails', function (): void {
    $server = TestServer::start([[Reply::noHandshake()]], tls: true);
    $responses = Client::concurrently(sharedClient(connectTimeout: 0.2), array_map(static fn(int $i): Request => new Request('GET', $server->uri('/' . $i)), range(1, 4)));

    expect(array_map(static fn(NetworkError $error): array => [$error->failure, $error->sent], $responses->failures))->toBe(array_fill(0, 4, [NetworkFailure::Tls, false]))
        ->and($server->accepted())->toBe(1);
});

it('reuses an idle HTTP/2 connection for the next request', function (): void {
    $server = TestServer::start([[Reply::h2(H2::settings()), ...answers(1, 3)]], tls: true, alpn: ['h2', 'http/1.1']);
    $client = sharedClient();

    expect((string) $client->sendRequest(new Request('GET', $server->uri('/1')))->getBody())->toBe('1')
        ->and((string) $client->sendRequest(new Request('GET', $server->uri('/3')))->getBody())->toBe('3')
        ->and($server->frames())->toHaveCount(1);
});

it('opens a new connection once the old one drains, and closes the old one after its last stream', function (): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), Reply::h2(H2::goaway(1, ErrorCode::NoError))->afterData(0)->delayed(150_000), Reply::h2(H2::response(1, 200, [], 'old'))->delayed(450_000)],
        [Reply::h2(H2::settings()), ...answers(1)],
    ]);
    $client = new Client(http2: Http2::PriorKnowledge);
    $late = new class ($client) implements ClientInterface {
        public function __construct(private readonly ClientInterface $client) {}

        #[Override]
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            if ($request->getUri()->getPath() === '/new') {
                Loop::running()->sleep(0.3);
            }

            return $this->client->sendRequest($request);
        }
    };
    $responses = Client::concurrently($late, ['old' => new Request('GET', $server->uri('/old')), 'new' => new Request('GET', $server->uri('/new'))]);

    expect(array_map(static fn(ResponseInterface $response): string => (string) $response->getBody(), $responses->responses))->toBe(['old' => 'old', 'new' => '1'])
        ->and($server->frames())->toHaveCount(2)
        ->and($server->ended())->toBe([0]);
});

it('waits for one handshake when an origin that speaks HTTP/2 has no live connection', function (): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'warm'))->thenClose()],
        [Reply::h2(H2::settings()), ...array_map(static fn(Reply $reply): Reply => $reply->delayed(100_000), answers(...range(1, 11, 2)))],
    ], tls: true, alpn: ['h2', 'http/1.1']);
    $client = sharedClient(connectionsPerOrigin: 6);
    $client->sendRequest(new Request('GET', $server->uri('/warm')));
    usleep(50_000);
    $responses = Client::concurrently($client, array_map(static fn(int $i): Request => new Request('GET', $server->uri('/' . $i)), range(1, 6)));

    expect(count($responses->responses))->toBe(6)
        ->and($server->accepted())->toBe(2);
});

it('lets waiting requests in when an idle connection raises its stream limit from 0', function (): void {
    $server = TestServer::start([[
        Reply::h2(H2::settings()),
        Reply::h2(H2::response(1, 200, [], 'warm') . H2::settings([3 => 0])),
        Reply::h2(H2::settings([3 => 2]))->afterData(0)->delayed(300_000),
        ...answers(3, 5),
    ]], tls: true, alpn: ['h2', 'http/1.1']);
    $client = sharedClient(connectionsPerOrigin: 1, timeout: 1.5);
    $client->sendRequest(new Request('GET', $server->uri('/warm')));
    $responses = Client::concurrently($client, [new Request('GET', $server->uri('/a')), new Request('GET', $server->uri('/b'))]);

    expect(array_map(static fn(ResponseInterface $response): string => (string) $response->getBody(), $responses->responses))->toEqualCanonicalizing(['3', '5'])
        ->and($server->accepted())->toBe(1);
});

it('opens another connection when an idle connection lowers its stream limit to 0', function (): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'warm')), Reply::h2(H2::settings([3 => 0]))->afterData(0)->delayed(50_000)],
        [Reply::h2(H2::settings()), ...answers(1)],
    ], tls: true, alpn: ['h2', 'http/1.1']);
    $client = sharedClient(connectionsPerOrigin: 2, timeout: 1);
    $client->sendRequest(new Request('GET', $server->uri('/warm')));
    usleep(150_000);

    expect((string) $client->sendRequest(new Request('GET', $server->uri('/next')))->getBody())->toBe('1')
        ->and($server->accepted())->toBe(2);
});

it('opens a new connection when an idle connection held at a stream limit of 0 closes', function (): void {
    $server = TestServer::start([
        [Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'warm') . H2::settings([3 => 0])), Reply::h2(H2::settings())->afterData(0)->delayed(150_000)->thenClose()],
        [Reply::h2(H2::settings()), ...answers(1)],
    ], tls: true, alpn: ['h2', 'http/1.1']);
    $client = sharedClient(connectionsPerOrigin: 1, timeout: 1);
    $client->sendRequest(new Request('GET', $server->uri('/warm')));

    expect((string) $client->sendRequest(new Request('GET', $server->uri('/next')))->getBody())->toBe('1')
        ->and($server->accepted())->toBe(2);
});
