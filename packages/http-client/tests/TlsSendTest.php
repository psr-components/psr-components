<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Message\Request;

afterEach(fn() => TestServer::stopAll());

function tlsFailureOf(Closure $send): NetworkError
{
    try {
        $send();
    } catch (NetworkError $error) {
        return $error;
    }

    throw new RuntimeException('No NetworkError was thrown.');
}

it('talks to a server its authority vouches for, sending SNI', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 6\r\n\r\nsecret")]], tls: true);
    $client = new Client(tls: new Tls(caFile: Certificates::authority()['caFile']));
    $response = $client->sendRequest(new Request('GET', $server->uri('/private')));

    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getBody())->toBe('secret')
        ->and($server->received()[0])->toStartWith("GET /private HTTP/1.1\r\nHost: localhost:{$server->port()}\r\n");
});

it('refuses a server it cannot verify', function (): void {
    $server = TestServer::start([[]], tls: true);
    $error = tlsFailureOf(fn() => new Client()->sendRequest(new Request('GET', $server->uri())));

    expect($error->failure)->toBe(NetworkFailure::Tls)
        ->and($error->sent)->toBeFalse()
        ->and($error->getMessage())->toContain('certificate')
        ->and($error->getMessage())->toContain('Tls(caFile: ...)');
});

it('skips verification only when told to', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n")]], tls: true);

    expect(new Client(tls: Tls::insecure())->sendRequest(new Request('GET', $server->uri()))->getStatusCode())->toBe(200);
});

it('refuses a certificate issued for another name', function (): void {
    $server = TestServer::start([[]], tls: true);
    $client = new Client(tls: new Tls(caFile: Certificates::authority()['caFile']));
    $error = tlsFailureOf(fn() => $client->sendRequest(new Request('GET', 'https://127.0.0.1:' . $server->port() . '/')));

    expect($error->failure)->toBe(NetworkFailure::Tls)->and($error->sent)->toBeFalse();
});

it('gives up on a handshake that never finishes', function (): void {
    $server = TestServer::start([[Reply::noHandshake()]], tls: true);
    $started = hrtime(true);
    $error = tlsFailureOf(fn() => new Client(connectTimeout: 0.3, tls: Tls::insecure())->sendRequest(new Request('GET', $server->uri())));

    expect($error->failure)->toBe(NetworkFailure::Tls)
        ->and($error->getMessage())->toContain("the TLS handshake with localhost did not finish: connectTimeout's 0.3 seconds ran out. Raise connectTimeout")
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(1.5);
});
