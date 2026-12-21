<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Tests\Support\Quic\Containers;
use PsrComponents\Http\Client\Tests\Support\Quic\Pump;
use PsrComponents\Http\Message\Request;

beforeEach(function (): void {
    if (getenv('QUIC_INTEROP') !== '1') {
        $this->markTestSkipped('QUIC_INTEROP is not set to 1. Set QUIC_INTEROP=1 with Docker running to run the QUIC interop tests against aioquic, Caddy, nginx and quiche.');
    }

    if (!Containers::available()) {
        $this->markTestSkipped('Docker is not available. Install and start Docker, and set QUIC_INTEROP=1, to run the QUIC interop tests against aioquic, Caddy, nginx and quiche.');
    }
});

afterEach(fn() => Containers::stopAll());

dataset('HTTP/3 servers', ['Caddy' => ['caddy'], 'nginx' => ['nginx'], 'quiche' => ['quiche']]);

it('fetches a small file over HTTP/3', function (string $name): void {
    $small = Pump::bytes(21, 1_000);
    $server = Containers::http3($name, ['small.bin' => $small]);
    $response = $server->client()->sendRequest(new Request('GET', $server->uri('/small.bin')));

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getProtocolVersion())->toBe('3')
        ->and((string) $response->getBody() === $small)->toBeTrue();
})->with('HTTP/3 servers')->group('interop-quic');

it('fetches a 9 MiB file byte for byte over HTTP/3', function (string $name): void {
    $large = Pump::bytes(22, 9 * 1_048_576);
    $server = Containers::http3($name, ['large.bin' => $large]);
    $response = $server->client()->sendRequest(new Request('GET', $server->uri('/large.bin')));
    $body = (string) $response->getBody();

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getProtocolVersion())->toBe('3')
        ->and(\strlen($body))->toBe(9 * 1_048_576)
        ->and($body === $large)->toBeTrue();
})->with('HTTP/3 servers')->group('interop-quic');

it('fetches 10 files at once through Client::concurrently() over HTTP/3', function (string $name): void {
    $files = [];

    foreach (range(0, 9) as $i) {
        $files['file-' . $i . '.bin'] = Pump::bytes(200 + $i, 50_000 + $i);
    }

    $server = Containers::http3($name, $files);
    $responses = Client::concurrently($server->client(), array_map(static fn(string $path): Request => new Request('GET', $server->uri('/' . $path)), array_combine(array_keys($files), array_keys($files))));

    expect($responses->failures)->toBe([])
        ->and(array_map(static fn(ResponseInterface $response): string => $response->getProtocolVersion() . ' ' . $response->getStatusCode(), $responses->responses))->toBe(array_fill_keys(array_keys($files), '3 200'))
        ->and(array_map(static fn(ResponseInterface $response): string => (string) $response->getBody(), $responses->responses) === $files)->toBeTrue();
})->with('HTTP/3 servers')->group('interop-quic');

it('gets a complete response to a 1 MiB POST to a static file, then serves a GET on the same client', function (string $name): void {
    $small = Pump::bytes(23, 1_000);
    $server = Containers::http3($name, ['small.bin' => $small]);
    $client = $server->client();
    $posted = $client->sendRequest(new Request('POST', $server->uri('/small.bin'), ['Content-Type' => 'application/octet-stream'], Pump::bytes(24, 1_048_576)));
    $postedBody = (string) $posted->getBody();
    $response = $client->sendRequest(new Request('GET', $server->uri('/small.bin')));

    expect($posted->getProtocolVersion())->toBe('3')
        ->and($posted->getStatusCode())->toBeGreaterThanOrEqual(200)->toBeLessThan(600)
        ->and($posted->hasHeader('Content-Length') ? \strlen($postedBody) : null)->toBe($posted->hasHeader('Content-Length') ? (int) $posted->getHeaderLine('Content-Length') : null)
        ->and($response->getStatusCode())->toBe(200)
        ->and((string) $response->getBody() === $small)->toBeTrue();
})->with('HTTP/3 servers')->group('interop-quic');
