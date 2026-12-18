<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Nghttpd;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Message\Request;

beforeEach(function (): void {
    if (Nghttpd::path() === null) {
        $this->markTestSkipped('nghttpd is not on PATH. Install nghttp2 to run the HTTP/2 interop tests.');
    }
});

afterEach(fn() => Nghttpd::stopAll());

function interopClient(bool $tls, int $connections = 8): Client
{
    return $tls
        ? new Client(connectionsPerOrigin: $connections, tls: new Tls(caFile: Certificates::authority()['caFile']))
        : new Client(connectionsPerOrigin: $connections, http2: Http2::PriorKnowledge);
}

dataset('transports', ['TLS with ALPN' => [true], 'h2c' => [false]]);

it('fetches a page over HTTP/2', function (bool $tls): void {
    $server = Nghttpd::start($tls, ['index.html' => 'hello']);
    $response = interopClient($tls)->sendRequest(new Request('GET', $server->uri('/index.html')));

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getProtocolVersion())->toBe('2')
        ->and((string) $response->getBody())->toBe('hello');
})->with('transports')->group('interop');

it('sends a large body and reads it back byte for byte', function (bool $tls): void {
    $server = Nghttpd::start($tls, ['echo' => '']);
    $body = random_bytes(200_000);
    $response = interopClient($tls)->sendRequest(new Request('POST', $server->uri('/echo'), ['Content-Type' => 'application/octet-stream'], $body));

    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getBody() === $body)->toBeTrue();
})->with('transports')->group('interop');

it('downloads a 1 MiB file', function (bool $tls): void {
    $file = random_bytes(1_048_576);
    $server = Nghttpd::start($tls, ['large.bin' => $file]);

    expect((string) interopClient($tls)->sendRequest(new Request('GET', $server->uri('/large.bin')))->getBody() === $file)->toBeTrue();
})->with('transports')->group('interop');

it('sends 20 requests at once over one connection', function (bool $tls): void {
    $server = Nghttpd::start($tls, ['index.html' => 'hello']);
    $responses = Client::concurrently(interopClient($tls, 1), array_map(static fn(int $i): Request => new Request('GET', $server->uri('/index.html?' . $i)), range(1, 20)), 20);

    expect(array_map(static fn(ResponseInterface $response): string => $response->getProtocolVersion() . ' ' . $response->getBody(), $responses->responses))->toBe(array_fill(0, 20, '2 hello'))
        ->and($responses->failures)->toBe([]);
})->with('transports')->group('interop');
