<?php

declare(strict_types=1);

use PsrComponents\Dns\Exceptions\NameNotFound;
use PsrComponents\Dns\Testing\FakeResolver;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Http3;
use PsrComponents\Http\Client\Internal\AltSvc\Registry;
use PsrComponents\Http\Client\Internal\Io\Connector;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Quic\CountingUdp;
use PsrComponents\Http\Client\Tests\Support\RecordingCache;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\SlowResolver;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Uri;

afterEach(fn() => TestServer::stopAll());

function resolutionFailure(Client $client, string $uri): NetworkError
{
    try {
        $client->sendRequest(new Request('GET', $uri));
    } catch (NetworkError $error) {
        return $error;
    }

    throw new RuntimeException('The request should have failed.');
}

function resolvedOk(): Reply
{
    return Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
}

it('asks the resolver it is given once per connection and never for an IP address', function (): void {
    $server = TestServer::start([[resolvedOk(), resolvedOk()], [resolvedOk()]]);
    $dns = new FakeResolver();
    $dns->returns('api.test', ['127.0.0.1']);
    $client = new Client(resolver: $dns);
    $statuses = [];

    foreach (['http://api.test:', 'http://api.test:', 'http://127.0.0.1:'] as $base) {
        $statuses[] = $client->sendRequest(new Request('GET', $base . $server->port() . '/'))->getStatusCode();
    }

    expect($dns->resolved())->toBe(['api.test'])
        ->and($statuses)->toBe([200, 200, 200])
        ->and($server->awaitAccepted(2))->toBe(2);
});

it('fails a name the system resolves to the server, localhost, as NetworkError Resolve, sent false, within a connectTimeout of 0.1 s when the resolver it is given takes 5 s, and connects nowhere', function (): void {
    $server = TestServer::start([[resolvedOk()]]);
    $started = hrtime(true);
    $error = resolutionFailure(new Client(connectTimeout: 0.1, resolver: new SlowResolver(5)), 'http://localhost:' . $server->port() . '/');
    $elapsed = (hrtime(true) - $started) / 1e9;

    expect([$error->failure, $error->sent, $elapsed < 1.0])->toBe([NetworkFailure::Resolve, false, true])
        ->and($server->awaitAccepted(1, 0.2))->toBe(0);
});

it('fails a name the resolver it is given refuses as NetworkError Resolve, sent false, and connects nowhere, though the system resolves that name, localhost, to the server', function (): void {
    $server = TestServer::start([[resolvedOk()]]);
    $dns = new FakeResolver();
    $dns->fails('localhost', new NameNotFound('localhost'));
    $error = resolutionFailure(new Client(resolver: $dns), 'http://localhost:' . $server->port() . '/');

    expect([$error->failure, $error->sent, str_contains($error->getMessage(), 'localhost')])->toBe([NetworkFailure::Resolve, false, true])
        ->and($dns->resolved())->toBe(['localhost'])
        ->and($server->awaitAccepted(1, 0.2))->toBe(0);
});

it('fails an Http3::Only request whose name the resolver refuses as NetworkError Resolve, sent false, and sends no datagram, though the system resolves that name, localhost, to the port that listens', function (): void {
    $udp = CountingUdp::start();
    $dns = new FakeResolver();
    $dns->fails('localhost', new NameNotFound('localhost'));
    $error = resolutionFailure(new Client(connectTimeout: 0.3, resolver: $dns, http3: Http3::Only), 'https://localhost:' . $udp->port . '/');

    expect([$error->failure, $error->sent, $udp->received(), $dns->resolved()])->toBe([NetworkFailure::Resolve, false, 0, ['localhost']]);
});

it('fails a request that a stored Alt-Svc advertisement sends to a race as NetworkError Resolve, sent false, when the resolver refuses its name, sends no datagram and keeps HTTP/3 for the origin', function (): void {
    $udp = CountingUdp::start();
    $origin = Connector::origin(new Uri('https://localhost:' . $udp->port . '/'));
    $cache = new RecordingCache();
    new Registry($cache)->learn($origin, 'h3=":' . $udp->port . '"');
    $dns = new FakeResolver();
    $dns->fails('localhost', new NameNotFound('localhost'));
    $error = resolutionFailure(new Client(connectTimeout: 0.3, resolver: $dns, http3: Http3::Negotiate, altSvc: $cache), 'https://localhost:' . $udp->port . '/');

    expect([$error->failure, $error->sent, $udp->received(), $dns->resolved(), new Registry($cache)->usable($origin)])->toBe([NetworkFailure::Resolve, false, 0, ['localhost'], true]);
});

it('fails a redirect to https://[v1.internal.example]/ as NetworkError Resolve, sent false, without asking the resolver for that name or any other', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 302 Found\r\nLocation: https://[v1.internal.example]/\r\nContent-Length: 0\r\n\r\n")]]);
    $dns = new FakeResolver();
    $error = resolutionFailure(new Client(resolver: $dns), $server->uri());

    expect([$error->failure, $error->sent, $error->getRequest()->getUri()->getHost()])->toBe([NetworkFailure::Resolve, false, '[v1.internal.example]'])
        ->and($error->getMessage())->toContain('brackets hold only an IPv6 address');
    $dns->assertNothingAsked();
});

it('refuses http://127.1/ as Resolve and reaches http://127.0.0.1/', function (): void {
    $server = TestServer::start([[resolvedOk()]]);
    $dns = new FakeResolver();
    $client = new Client(resolver: $dns);
    $refused = resolutionFailure($client, 'http://127.1:' . $server->port() . '/');
    $reached = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->port() . '/'));

    expect([$refused->failure, $reached->getStatusCode()])->toBe([NetworkFailure::Resolve, 200]);
    $dns->assertNothingAsked();
});

it('raises no blocking retry after a refused first address: a FakeResolver answering ::1 then 127.0.0.1 is served within the 250 ms stagger', function (): void {
    $server = TestServer::start([[resolvedOk()]]);
    $dns = new FakeResolver();
    $dns->returns('two.test', ['::1', '127.0.0.1']);
    $client = new Client(resolver: $dns);
    $started = hrtime(true);
    $response = $client->sendRequest(new Request('GET', 'http://two.test:' . $server->port() . '/'));
    $elapsed = (hrtime(true) - $started) / 1e9;

    expect([$response->getStatusCode(), $elapsed < 0.25])->toBe([200, true]);
});

it('reports every dial failure as NetworkError with sent false', function (Closure $request, NetworkFailure $failure): void {
    $error = $request();

    expect([$error->failure, $error->sent])->toBe([$failure, false]);
})->with([
    'Resolve' => [static function (): NetworkError {
        $dns = new FakeResolver();
        $dns->fails('gone.test', new NameNotFound('gone.test'));

        return resolutionFailure(new Client(resolver: $dns), 'http://gone.test/');
    }, NetworkFailure::Resolve],
    'Connect' => [static fn(): NetworkError => resolutionFailure(new Client(resolver: new FakeResolver()), 'http://127.0.0.1:' . TestServer::closedPort() . '/'), NetworkFailure::Connect],
    'Tls' => [static function (): NetworkError {
        $server = TestServer::start([[]], tls: true);

        return resolutionFailure(new Client(), $server->uri());
    }, NetworkFailure::Tls],
]);
