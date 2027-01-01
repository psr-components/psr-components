<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Http3;
use PsrComponents\Http\Client\Internal\AltSvc\Registry;
use PsrComponents\Http\Client\Internal\Io\Connector;
use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\H2;
use PsrComponents\Http\Client\Tests\Support\Http3\H3;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Reply;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Pair;
use PsrComponents\Http\Client\Tests\Support\RecordingCache;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Uri;

afterEach(function (): void {
    TestServer::stopAll();
    H3Server::stopAll();
});

it('sends the next client sharing the altSvc cache over HTTP/3 once a TCP response advertises h3', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, ['alt-svc' => 'h3=":' . $port . '"'], 'tcp'))]], [H3Reply::response(200, [], 'quic')]);
    $cache = new RecordingCache();
    $first = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/first')));
    $second = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/second')));

    expect($first->getProtocolVersion())->toBe('2')
        ->and((string) $first->getBody())->toBe('tcp')
        ->and($second->getProtocolVersion())->toBe('3')
        ->and((string) $second->getBody())->toBe('quic')
        ->and(array_map(static fn(array $request): string => array_column($request['fields'], 1, 0)[':path'], $pair->h3?->requests() ?? []))->toBe(['/second']);
});

it('reuses its pooled HTTP/2 connection after learning h3 instead of opening HTTP/3', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, ['alt-svc' => 'h3=":' . $port . '"'], 'one')), Reply::h2(H2::response(3, 200, [], 'two'))]], [H3Reply::response(200, [], 'quic')]);
    $client = new Client(tls: $pair->tls(), http3: Http3::Negotiate);
    $first = $client->sendRequest(new Request('GET', $pair->uri('/one')));
    $second = $client->sendRequest(new Request('GET', $pair->uri('/two')));

    expect([$first->getProtocolVersion(), (string) $first->getBody()])->toBe(['2', 'one'])
        ->and([$second->getProtocolVersion(), (string) $second->getBody()])->toBe(['2', 'two'])
        ->and($pair->tcp->accepted())->toBe(1)
        ->and($pair->h3?->requests())->toBe([])
        ->and($pair->h3?->connections())->toBe(0);
});

it('opens its next connection over HTTP/3 once an HTTP/1.1 server that advertised h3 closes the connection', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::with("HTTP/1.1 200 OK\r\nAlt-Svc: h3=\":" . $port . "\"\r\nConnection: close\r\nContent-Length: 3\r\n\r\ntcp")]], [H3Reply::response(200, [], 'quic')], h2: false);
    $client = new Client(tls: $pair->tls(), http3: Http3::Negotiate);
    $first = $client->sendRequest(new Request('GET', $pair->uri('/first')));
    $second = $client->sendRequest(new Request('GET', $pair->uri('/second')));

    expect([$first->getProtocolVersion(), (string) $first->getBody()])->toBe(['1.1', 'tcp'])
        ->and([$second->getProtocolVersion(), (string) $second->getBody()])->toBe(['3', 'quic'])
        ->and($pair->tcp->accepted())->toBe(1)
        ->and($pair->h3?->connections())->toBe(1);
});

it('stops opening HTTP/3 connections after Alt-Svc: clear on an HTTP/3 response, while the pooled one carries on', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'tcp'))]], [H3Reply::response(200, ['alt-svc' => 'clear'], 'one'), H3Reply::response(200, [], 'two')]);
    $cache = new RecordingCache();
    new Registry($cache)->learn(Connector::origin(new Uri($pair->uri())), 'h3=":' . $pair->port() . '"');
    $client = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache);
    $first = $client->sendRequest(new Request('GET', $pair->uri('/one')));
    $second = $client->sendRequest(new Request('GET', $pair->uri('/two')));
    $next = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/three')));

    expect([$first->getProtocolVersion(), (string) $first->getBody()])->toBe(['3', 'one'])
        ->and([$second->getProtocolVersion(), (string) $second->getBody()])->toBe(['3', 'two'])
        ->and($pair->h3?->connections())->toBe(1)
        ->and([$next->getProtocolVersion(), (string) $next->getBody()])->toBe(['2', 'tcp'])
        ->and($cache->values)->toBe([]);
});

it('never uses HTTP/3 when Alt-Svc names another port, another host or a draft version', function (Closure $field): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, ['alt-svc' => $field($port)], 'one'))], [Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'two'))]], [H3Reply::response(200, [], 'quic')]);
    $cache = new RecordingCache();
    $first = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/one')));
    $second = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/two')));

    expect([$first->getProtocolVersion(), (string) $first->getBody()])->toBe(['2', 'one'])
        ->and([$second->getProtocolVersion(), (string) $second->getBody()])->toBe(['2', 'two'])
        ->and($pair->h3?->connections())->toBe(0)
        ->and($cache->values)->toBe([]);
})->with([
    'another port' => [static fn(int $port): string => 'h3=":1"'],
    'another host' => [static fn(int $port): string => 'h3="localhost:' . $port . '"'],
    'h3-29' => [static fn(int $port): string => 'h3-29=":' . $port . '"'],
]);

it('learns h3 from a redirect in the middle of a chain for the origin that sent it', function (): void {
    $other = null;
    $pair = Pair::start(static function (int $port) use (&$other): array {
        $other = TestServer::start([[Reply::with("HTTP/1.1 302 Found\r\nLocation: https://127.0.0.1:" . $port . "/moved\r\nContent-Length: 0\r\n\r\n"), Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\ndone")]], tls: true, alpn: ['http/1.1'], ipAddress: true);

        return [[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 302, ['location' => 'https://127.0.0.1:' . $other->port() . '/done', 'alt-svc' => 'h3=":' . $port . '"']))]];
    }, [H3Reply::response(200, [], 'quic')]);
    $start = 'https://127.0.0.1:' . $other?->port() . '/start';
    $cache = new RecordingCache();
    $redirected = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $start));
    $next = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/again')));

    expect([$redirected->getStatusCode(), (string) $redirected->getBody()])->toBe([200, 'done'])
        ->and([$next->getProtocolVersion(), (string) $next->getBody()])->toBe(['3', 'quic'])
        ->and(array_keys($cache->values))->toBe([Registry::KEY_PREFIX . sha1(Connector::origin(new Uri($pair->uri())))]);
});

it('falls back to TCP after 250 ms when UDP is silent, then goes straight to TCP for the next client', function (): void {
    $pair = Pair::silent(static fn(int $port): array => [[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'one'))], [Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'two'))]]);
    $cache = new RecordingCache();
    new Registry($cache)->learn(Connector::origin(new Uri($pair->uri())), 'h3=":' . $pair->port() . '"');
    $started = hrtime(true);
    $first = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/one')));
    $firstElapsed = (hrtime(true) - $started) / 1e9;
    $sent = $pair->datagrams();
    $started = hrtime(true);
    $second = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/two')));
    $secondElapsed = (hrtime(true) - $started) / 1e9;

    expect([$first->getProtocolVersion(), (string) $first->getBody()])->toBe(['2', 'one'])
        ->and($firstElapsed)->toBeGreaterThanOrEqual(0.25)
        ->and($sent)->toBeGreaterThan(0)
        ->and([$second->getProtocolVersion(), (string) $second->getBody()])->toBe(['2', 'two'])
        ->and($secondElapsed)->toBeLessThan(0.2)
        ->and($pair->datagrams())->toBe(0);
});

it('goes over TCP without an exception when it rejects the HTTP/3 certificate, and the next client goes straight to TCP', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'one'))], [Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'two'))]], [], trusted: false);
    $cache = new RecordingCache();
    $key = Registry::KEY_PREFIX . sha1(Connector::origin(new Uri($pair->uri())));
    new Registry($cache)->learn(Connector::origin(new Uri($pair->uri())), 'h3=":' . $pair->port() . '"');
    $first = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/one')));
    $broken = $cache->values[$key] ?? null;
    $second = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/two')));

    expect([$first->getProtocolVersion(), (string) $first->getBody()])->toBe(['2', 'one'])
        ->and($broken['broken'] ?? 0)->toBeGreaterThan(time())
        ->and([$second->getProtocolVersion(), (string) $second->getBody()])->toBe(['2', 'two'])
        ->and($cache->values[$key] ?? null)->toBe($broken)
        ->and($pair->h3?->connections())->toBe(0);
});

it('goes over TCP without an exception when the HTTP/3 server sends a HelloRetryRequest cookie too large to send back', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'one'))]], [], retryCookie: 65_400);
    $cache = new RecordingCache();
    new Registry($cache)->learn(Connector::origin(new Uri($pair->uri())), 'h3=":' . $pair->port() . '"');
    $response = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/one')));

    expect([$response->getProtocolVersion(), (string) $response->getBody()])->toBe(['2', 'one']);
});

it('sends a burst of requests from a cold pool over one QUIC connection after one race', function (Http2 $http2): void {
    $pair = Pair::start(static fn(int $port): array => [[]], array_fill(0, 10, H3Reply::response(200, [], 'ok')));
    $cache = new RecordingCache();
    new Registry($cache)->learn(Connector::origin(new Uri($pair->uri())), 'h3=":' . $pair->port() . '"');
    $requests = array_map(static fn(int $index): Request => new Request('GET', $pair->uri('/' . $index)), range(0, 9));
    $responses = Client::concurrently(new Client(tls: $pair->tls(), http2: $http2, http3: Http3::Negotiate, altSvc: $cache), $requests, 10);

    expect($responses->failures)->toBe([])
        ->and(array_map(static fn(ResponseInterface $response): string => $response->getProtocolVersion(), $responses->responses))->toBe(array_fill(0, 10, '3'))
        ->and($pair->h3?->connections())->toBe(1)
        ->and(count($pair->h3?->requests() ?? []))->toBe(10)
        ->and($pair->tcp->accepted())->toBe(0);
})->with([
    'HTTP/2 negotiated' => [Http2::Negotiate],
    'HTTP/2 off' => [Http2::Off],
]);

it('throws NetworkError when the HTTP/3 connection the race picked closes before the first response, and the next client goes over TCP', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'tcp'))]], [H3Reply::silent()->thenClose(0x101)]);
    $cache = new RecordingCache();
    new Registry($cache)->learn(Connector::origin(new Uri($pair->uri())), 'h3=":' . $pair->port() . '"');
    $client = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache);

    expect(fn() => $client->sendRequest(new Request('GET', $pair->uri('/one'))))->toThrow(function (NetworkError $error): void {
        expect($error->failure)->toBe(NetworkFailure::Closed);
    });

    $next = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/two')));

    expect([$next->getProtocolVersion(), (string) $next->getBody()])->toBe(['2', 'tcp'])
        ->and($pair->h3?->connections())->toBe(1);
});

it('marks the origin broken when the HTTP/3 connection it opened to retry a request closes before the response', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::with("HTTP/1.1 200 OK\r\nAlt-Svc: h3=\":" . $port . "\"\r\nContent-Length: 3\r\n\r\none")], [Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 3\r\n\r\ntwo")]], [H3Reply::silent()->thenClose(0x101)], h2: false);
    $cache = new RecordingCache();
    $client = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache);
    $first = $client->sendRequest(new Request('GET', $pair->uri('/one')));

    expect([$first->getProtocolVersion(), (string) $first->getBody()])->toBe(['1.1', 'one'])
        ->and(fn() => $client->sendRequest(new Request('GET', $pair->uri('/retried'))))->toThrow(function (NetworkError $error): void {
            expect($error->failure)->toBe(NetworkFailure::Closed);
        });

    $next = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/two')));

    expect([$next->getProtocolVersion(), (string) $next->getBody()])->toBe(['1.1', 'two'])
        ->and($pair->h3?->connections())->toBe(1);
});

it('keeps using HTTP/3 when the server refuses the first request on a new HTTP/3 connection before processing it', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'tcp'))]], [H3Reply::reset(0x10b), H3Reply::response(200, [], 'retried'), H3Reply::response(200, [], 'next')]);
    $cache = new RecordingCache();
    new Registry($cache)->learn(Connector::origin(new Uri($pair->uri())), 'h3=":' . $pair->port() . '"');
    $first = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/one')));
    $next = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/two')));

    expect([$first->getProtocolVersion(), (string) $first->getBody()])->toBe(['3', 'retried'])
        ->and([$next->getProtocolVersion(), (string) $next->getBody()])->toBe(['3', 'next'])
        ->and($pair->tcp->accepted())->toBe(0);
});

it('keeps using HTTP/3 when the response headers on a new HTTP/3 connection arrive but its body outlasts the request\'s own time', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'tcp'))]], [H3Reply::raw(H3::headers([[':status', '200']]), false), H3Reply::response(200, [], 'next')]);
    $cache = new RecordingCache();
    $key = Registry::KEY_PREFIX . sha1(Connector::origin(new Uri($pair->uri())));
    new Registry($cache)->learn(Connector::origin(new Uri($pair->uri())), 'h3=":' . $pair->port() . '"');
    $client = new Client(timeout: 0.5, tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache);

    expect(fn() => $client->sendRequest(new Request('GET', $pair->uri('/slow'))))->toThrow(function (NetworkError $error): void {
        expect($error->failure)->toBe(NetworkFailure::Timeout);
    });

    $broken = $cache->values[$key]['broken'] ?? null;
    $next = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/next')));

    expect($broken)->toBe(0)
        ->and([$next->getProtocolVersion(), (string) $next->getBody()])->toBe(['3', 'next'])
        ->and($pair->tcp->accepted())->toBe(0);
});

it('marks the origin broken when the response headers on a new HTTP/3 connection do not arrive within the request\'s own time', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'tcp'))]], [H3Reply::response(200, [], 'slow')->delayed(1_500_000)]);
    $cache = new RecordingCache();
    $key = Registry::KEY_PREFIX . sha1(Connector::origin(new Uri($pair->uri())));
    new Registry($cache)->learn(Connector::origin(new Uri($pair->uri())), 'h3=":' . $pair->port() . '"');
    $client = new Client(timeout: 0.5, tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache);

    expect(fn() => $client->sendRequest(new Request('GET', $pair->uri('/slow'))))->toThrow(function (NetworkError $error): void {
        expect($error->failure)->toBe(NetworkFailure::Timeout);
    });

    $broken = $cache->values[$key]['broken'] ?? 0;
    $next = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/next')));

    expect($broken)->toBeGreaterThan(time())
        ->and([$next->getProtocolVersion(), (string) $next->getBody()])->toBe(['2', 'tcp'])
        ->and($pair->h3?->connections())->toBe(1);
});

it('marks the origin broken when an HTTP/3 server drops every datagram after the handshake, and sends the next requests over TCP', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'same'))], [Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'other'))]], [H3Reply::response(200, [], 'quic')], blackHole: true);
    $cache = new RecordingCache();
    $key = Registry::KEY_PREFIX . sha1(Connector::origin(new Uri($pair->uri())));
    new Registry($cache)->learn(Connector::origin(new Uri($pair->uri())), 'h3=":' . $pair->port() . '"');
    $client = new Client(timeout: 0.5, tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache);

    expect(fn() => $client->sendRequest(new Request('GET', $pair->uri('/lost'))))->toThrow(function (NetworkError $error): void {
        expect($error->failure)->toBe(NetworkFailure::Timeout);
    });

    $broken = $cache->values[$key]['broken'] ?? 0;
    $same = $client->sendRequest(new Request('GET', $pair->uri('/same')));
    $other = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri('/other')));

    expect($broken)->toBeGreaterThan(time())
        ->and([$same->getProtocolVersion(), (string) $same->getBody()])->toBe(['2', 'same'])
        ->and([$other->getProtocolVersion(), (string) $other->getBody()])->toBe(['2', 'other'])
        ->and($pair->h3?->requests())->toBe([])
        ->and($pair->tcp->accepted())->toBe(2);
});

it('stays on TCP and sends no UDP when ext-openssl lacks what QUIC needs', function (): void {
    $detected = new ReflectionProperty(Capabilities::class, 'detected');
    $previous = $detected->getValue();
    $detected->setValue(null, new Capabilities(['aes-128-gcm', 'aes-128-ecb'], true, true, false, true));
    $elapsed = [];

    try {
        do {
            $pair = Pair::silent(static fn(int $port): array => [[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'tcp'))]]);
            $cache = new RecordingCache();
            new Registry($cache)->learn(Connector::origin(new Uri($pair->uri())), 'h3=":' . $pair->port() . '"');
            $started = hrtime(true);
            $response = new Client(tls: $pair->tls(), http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri()));
            $elapsed[] = (hrtime(true) - $started) / 1e9;

            expect([$response->getProtocolVersion(), (string) $response->getBody()])->toBe(['2', 'tcp'])
                ->and($pair->datagrams())->toBe(0);
        } while (min($elapsed) >= 0.25 && count($elapsed) < 5);
    } finally {
        $detected->setValue(null, $previous);
    }

    expect(min($elapsed))->toBeLessThan(0.25);
});
