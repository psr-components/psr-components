<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Http3;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Quic\Containers;
use PsrComponents\Http\Client\Tests\Support\Quic\Pump;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Message\Request;
use PsrComponents\SimpleCache\SimpleCache;

beforeEach(function (): void {
    if (getenv('QUIC_INTEROP') !== '1') {
        $this->markTestSkipped('QUIC_INTEROP is not set to 1. Set QUIC_INTEROP=1 with Docker running to run the QUIC interop tests against aioquic, Caddy, nginx and quiche.');
    }

    if (!Containers::available()) {
        $this->markTestSkipped('Docker is not available. Install and start Docker, and set QUIC_INTEROP=1, to run the QUIC interop tests against aioquic, Caddy, nginx and quiche.');
    }
});

afterEach(fn() => Containers::stopAll());

dataset('servers with HTTP/2 and HTTP/3 on one port', ['Caddy' => ['caddy'], 'nginx' => ['nginx']]);

it('learns h3 from Alt-Svc over HTTP/2, then a second client sharing the cache fetches over HTTP/3', function (string $name): void {
    $small = Pump::bytes(31, 1_000);
    $large = Pump::bytes(32, 9 * 1_048_576);
    $server = Containers::negotiate($name, ['small.bin' => $small, 'large.bin' => $large]);
    $cache = new SimpleCache();
    $tls = new Tls(caFile: Certificates::authority()['caFile']);

    $first = new Client(tls: $tls, http3: Http3::Negotiate, altSvc: $cache)->sendRequest(new Request('GET', $server->uri('/small.bin')));

    expect($first->getStatusCode())->toBe(200)
        ->and($first->getProtocolVersion())->toBe('2')
        ->and($first->getHeaderLine('Alt-Svc'))->toContain('h3=":' . $server->port . '"')
        ->and((string) $first->getBody() === $small)->toBeTrue();

    $client = new Client(tls: $tls, http3: Http3::Negotiate, altSvc: $cache);
    $second = $client->sendRequest(new Request('GET', $server->uri('/small.bin')));

    expect($second->getStatusCode())->toBe(200)
        ->and($second->getProtocolVersion())->toBe('3')
        ->and((string) $second->getBody() === $small)->toBeTrue();

    $response = $client->sendRequest(new Request('GET', $server->uri('/large.bin')));
    $body = (string) $response->getBody();

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getProtocolVersion())->toBe('3')
        ->and(\strlen($body))->toBe(9 * 1_048_576)
        ->and($body === $large)->toBeTrue();
})->with('servers with HTTP/2 and HTTP/3 on one port')->group('interop-quic');
