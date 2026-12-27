<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Http3;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Descriptors;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Reply;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Message\Request;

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
        ->and($error?->reason)->toBe('the socket has descriptor 1024 or higher, which is beyond what stream_select() can watch. PHP 8.6 lifts this limit; on PHP 8.5, keep fewer files and sockets open');
})->skip(PHP_VERSION_ID >= 80_600, 'Io\Poll has no descriptor limit.');

it('sends over a socket numbered 1,024 or higher on PHP 8.6', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")]]);
    $body = Descriptors::high(static fn(): string => (string) new Client(timeout: 2)->sendRequest(new Request('GET', $server->uri()))->getBody());

    expect($body)->toBe('ok');
})->skip(PHP_VERSION_ID < 80_600, 'stream_select() cannot watch it.');

it('says why the PHP QUIC transport cannot use a UDP socket numbered 1,024 or higher, on every PHP version', function (): void {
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
        ->and($error?->reason)->toBe('the UDP socket of this QUIC connection has descriptor 1024 or higher, which is beyond what stream_select() can watch, and the PHP QUIC transport checks its socket with stream_select() on every PHP version. Keep fewer files and sockets open, or set http3: Http3::Off');
})->skip(extension_loaded('psr_http'), 'The psr_http extension carries QUIC instead of the PHP transport.');
