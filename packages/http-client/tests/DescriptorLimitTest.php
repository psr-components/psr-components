<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Http3;
use PsrComponents\Http\Client\Internal\AltSvc\Registry;
use PsrComponents\Http\Client\Internal\Io\Connector;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Descriptors;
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

it('says why a socket numbered 1,024 or higher cannot be used on PHP 8.5', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")]]);
    $error = Descriptors::high(static function () use ($server): ?NetworkError {
        try {
            new Client(timeout: 2)->sendRequest(new Request('GET', $server->uri()));
        } catch (NetworkError $caught) {
            return $caught;
        }

        return null;
    });

    expect($error?->failure)->toBe(NetworkFailure::Connect)
        ->and($error?->sent)->toBeFalse()
        ->and($error?->reason)->toBe('the socket has descriptor 1024 or higher, which is beyond what stream_select() can watch. Keep fewer files and sockets open, or run where the runtime waits with Io\\Poll (PHP 8.6 or later, except on Windows)');
})->skip(PHP_VERSION_ID >= 80_600, 'Io\Poll has no descriptor limit.');

it('sends over a socket numbered 1,024 or higher on PHP 8.6', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")]]);
    $body = Descriptors::high(static fn(): string => (string) new Client(timeout: 2)->sendRequest(new Request('GET', $server->uri()))->getBody());

    expect($body)->toBe('ok');
})->skip(PHP_VERSION_ID < 80_600, 'stream_select() cannot watch it.');

it('says why the PHP QUIC transport cannot use a UDP socket numbered 1,024 or higher on PHP 8.5', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'ok')]);
    $error = Descriptors::high(static function () use ($server): ?NetworkError {
        try {
            new Client(tls: $server->tls(), timeout: 2, http3: Http3::Only)->sendRequest(new Request('GET', $server->uri()));
        } catch (NetworkError $caught) {
            return $caught;
        }

        return null;
    });

    expect($error?->failure)->toBe(NetworkFailure::Connect)
        ->and($error?->sent)->toBeFalse()
        ->and($error?->reason)->toBe('the UDP socket of this QUIC connection has descriptor 1024 or higher, which is beyond what stream_select() can watch. Keep fewer files and sockets open, run where the runtime waits with Io\\Poll (PHP 8.6 or later, except on Windows), or set http3: Http3::Off');
})->skip(extension_loaded('psr_http'), 'The psr_http extension carries QUIC instead of the PHP transport.')->skip(PHP_VERSION_ID >= 80_600, 'Io\Poll has no descriptor limit.');

it('sends over HTTP/3 on a UDP socket numbered 1,024 or higher on PHP 8.6, on the PHP transport', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'ok')]);
    $body = Descriptors::high(static fn(): string => (string) new Client(tls: $server->tls(), timeout: 2, http3: Http3::Only)->sendRequest(new Request('GET', $server->uri()))->getBody());

    expect($body)->toBe('ok');
})->skip(extension_loaded('psr_http'), 'The psr_http extension carries QUIC instead of the PHP transport.')->skip(PHP_VERSION_ID < 80_600, 'stream_select() cannot watch it.');

it('sends over TCP with Http3::Negotiate when the PHP QUIC transport refuses a UDP socket numbered 1,024 or higher, and stops trying HTTP/3 with the origin', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 3\r\n\r\ntcp")]], [H3Reply::response(200, [], 'quic')], h2: false);
    $cache = new RecordingCache();
    $origin = Connector::origin(new Uri($pair->uri()));
    new Registry($cache)->learn($origin, 'h3=":' . $pair->port() . '"');
    $low = fopen(__FILE__, 'r');
    $cache->onSet = static function () use (&$low): void {
        if (is_resource($low)) {
            fclose($low);
        }
    };
    $response = Descriptors::high(static fn() => new Client(tls: $pair->tls(), timeout: 2, http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $pair->uri())));

    expect([$response->getProtocolVersion(), (string) $response->getBody()])->toBe(['1.1', 'tcp'])
        ->and($pair->tcp->accepted())->toBe(1)
        ->and($pair->h3?->requests())->toBe([])
        ->and(new Registry($cache)->usable($origin))->toBeFalse();
})->skip(extension_loaded('psr_http'), 'The psr_http extension carries QUIC instead of the PHP transport.')->skip(PHP_VERSION_ID >= 80_600, 'Io\Poll has no descriptor limit, so the PHP QUIC transport does not refuse the socket.');
