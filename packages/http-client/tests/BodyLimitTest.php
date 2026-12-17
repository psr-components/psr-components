<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\ResponseError;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Message\Request;

afterEach(fn() => TestServer::stopAll());

function sized(string $body): Reply
{
    return Reply::with("HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
}

it('accepts a body up to maxBodySize', function (): void {
    $server = TestServer::start([[sized('0123456789')]]);

    expect((string) new Client(maxBodySize: 10)->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe('0123456789');
});

it('accepts an empty body with a maxBodySize of 0', function (): void {
    $server = TestServer::start([[sized('')]]);

    expect((string) new Client(maxBodySize: 0)->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe('');
});

it('rejects a body larger than maxBodySize, whatever its framing', function (Reply $reply): void {
    $server = TestServer::start([[$reply]]);

    expect(fn() => new Client(maxBodySize: 10)->sendRequest(new Request('GET', $server->uri())))
        ->toThrow(ResponseError::class, 'the response body is larger than the maxBodySize option of 10 bytes');
})->with([
    'Content-Length' => [fn(): Reply => sized('0123456789A')],
    'chunked' => [fn(): Reply => Reply::with("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n6\r\n012345\r\n5\r\n6789A\r\n0\r\n\r\n")],
    'until close' => [fn(): Reply => Reply::with("HTTP/1.1 200 OK\r\n\r\n0123456789A")->thenClose()],
]);

it('counts the decompressed size', function (): void {
    if (!extension_loaded('zlib')) {
        $this->markTestSkipped('Decompression needs ext-zlib.');
    }

    $gzip = (string) gzencode(str_repeat('a', 11));
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: " . strlen($gzip) . "\r\n\r\n" . $gzip)]]);

    expect(strlen($gzip))->toBeGreaterThan(10)
        ->and(fn() => new Client(maxBodySize: 11)->sendRequest(new Request('GET', $server->uri())))->not->toThrow(ResponseError::class);
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: " . strlen($gzip) . "\r\n\r\n" . $gzip)]]);

    expect(fn() => new Client(maxBodySize: 10)->sendRequest(new Request('GET', $server->uri())))
        ->toThrow(ResponseError::class, 'the response body is larger than the maxBodySize option of 10 bytes');
});

it('opens a new connection after a body over the limit', function (): void {
    $server = TestServer::start([[sized('0123456789A'), sized('ok')], [sized('ok')]]);
    $client = new Client(maxBodySize: 10);

    expect(fn() => $client->sendRequest(new Request('GET', $server->uri())))->toThrow(ResponseError::class);
    expect((string) $client->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe('ok')
        ->and(array_map(count(...), $server->connections()))->toBe([1, 1]);
});
