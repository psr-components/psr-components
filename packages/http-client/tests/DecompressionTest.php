<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\ResponseError;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Message\Request;

beforeEach(function (): void {
    if (!extension_loaded('zlib')) {
        $this->markTestSkipped('Decompression needs ext-zlib.');
    }
});

afterEach(fn() => TestServer::stopAll());

function encoded(string $coding, string $body, bool $chunked = false): Reply
{
    $framing = $chunked
        ? "Transfer-Encoding: chunked\r\n\r\n" . implode('', array_map(static fn(string $piece): string => dechex(strlen($piece)) . "\r\n{$piece}\r\n", str_split($body, 7))) . "0\r\n\r\n"
        : 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body;

    return Reply::with("HTTP/1.1 200 OK\r\nContent-Encoding: {$coding}\r\n{$framing}");
}

it('asks for compressed responses and decodes them', function (string $coding, string $body, bool $chunked): void {
    $text = str_repeat('hello world ', 50);
    $server = TestServer::start([[encoded($coding, $body === 'gzip' ? gzencode($text) : ($body === 'zlib' ? gzcompress($text) : gzdeflate($text)), $chunked)]]);
    $response = new Client()->sendRequest(new Request('GET', $server->uri()));

    expect((string) $response->getBody())->toBe($text)
        ->and($response->hasHeader('Content-Encoding'))->toBeFalse()
        ->and($response->getHeaderLine('Content-Length'))->toBe((string) strlen($text))
        ->and($response->hasHeader('Transfer-Encoding'))->toBeFalse()
        ->and($server->received()[0])->toContain("\r\nAccept-Encoding: gzip, deflate\r\n");
})->with([
    'gzip' => ['gzip', 'gzip', false],
    'x-gzip' => ['x-gzip', 'gzip', false],
    'zlib deflate' => ['deflate', 'zlib', false],
    'raw deflate' => ['Deflate', 'raw', false],
    'chunked gzip' => ['gzip', 'gzip', true],
    'chunked raw deflate' => ['deflate', 'raw', true],
]);

it('leaves the body alone when the caller asked for an encoding', function (): void {
    $gzip = gzencode('hello');
    $server = TestServer::start([[encoded('gzip', $gzip)]]);
    $response = new Client()->sendRequest(new Request('GET', $server->uri(), ['Accept-Encoding' => 'gzip']));

    expect((string) $response->getBody())->toBe($gzip)
        ->and($response->getHeaderLine('Content-Encoding'))->toBe('gzip')
        ->and($response->getHeaderLine('Content-Length'))->toBe((string) strlen($gzip));
});

it('returns codings it does not know untouched', function (): void {
    $server = TestServer::start([[encoded('br', 'brotli bytes')]]);
    $response = new Client()->sendRequest(new Request('GET', $server->uri()));

    expect((string) $response->getBody())->toBe('brotli bytes')
        ->and($response->getHeaderLine('Content-Encoding'))->toBe('br');
});

it('keeps the headers of a compressed response without a body', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: 30\r\n\r\n")]]);
    $response = new Client()->sendRequest(new Request('HEAD', $server->uri()));

    expect($response->getHeaderLine('Content-Encoding'))->toBe('gzip')
        ->and($response->getHeaderLine('Content-Length'))->toBe('30');
});

it('rejects a body that does not decompress', function (string $coding, string $body): void {
    $server = TestServer::start([[encoded($coding, $body)]]);

    expect(fn() => new Client()->sendRequest(new Request('GET', $server->uri())))
        ->toThrow(ResponseError::class, 'the response body could not be decompressed');
})->with([
    'gzip' => ['gzip', 'not gzip at all'],
    'truncated gzip' => ['gzip', substr((string) gzencode(str_repeat('a', 1_000)), 0, 10)],
    'one byte of deflate' => ['deflate', 'x'],
]);

it('accepts an empty compressed body', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: 0\r\n\r\n")]]);
    $response = new Client()->sendRequest(new Request('GET', $server->uri()));

    expect((string) $response->getBody())->toBe('')
        ->and($response->getHeaderLine('Content-Length'))->toBe('0');
});

function zeros(int $bytes): string
{
    return (string) gzencode(str_repeat("\0", $bytes));
}

it('rejects a body that decompresses past maxCompressionRatio once past 16 MiB', function (bool $chunked): void {
    $server = TestServer::start([[encoded('gzip', zeros(16 * 1_048_576 + 1), $chunked)]]);

    expect(fn() => new Client()->sendRequest(new Request('GET', $server->uri())))
        ->toThrow(ResponseError::class, 'the response body decompresses to more than the maxCompressionRatio option of 100 times its compressed size');
})->with(['Content-Length' => false, 'chunked' => true]);

it('accepts a highly compressed body up to 16 MiB decoded', function (): void {
    $server = TestServer::start([[encoded('gzip', zeros(16 * 1_048_576))]]);

    expect(new Client()->sendRequest(new Request('GET', $server->uri()))->getBody()->getSize())->toBe(16 * 1_048_576);
});

it('accepts a 20 MiB repetitive body at about 344:1 once maxCompressionRatio allows it', function (): void {
    $text = str_repeat('{"id":1,"name":"example","tags":["a","b"]},', intdiv(20 * 1_048_576, 43));
    $gzip = (string) gzencode($text);
    $server = TestServer::start([[encoded('gzip', $gzip)], [encoded('gzip', $gzip)]]);

    expect(intdiv(strlen($text), strlen($gzip)))->toBe(343)
        ->and(new Client(maxCompressionRatio: 400)->sendRequest(new Request('GET', $server->uri()))->getBody()->getSize())->toBe(strlen($text))
        ->and(fn() => new Client()->sendRequest(new Request('GET', $server->uri())))
        ->toThrow(ResponseError::class, 'the maxCompressionRatio option of 100 times its compressed size');
});

it('accepts a larger body that compresses less than maxCompressionRatio', function (): void {
    $text = bin2hex(random_bytes(1_572_864));
    $server = TestServer::start([[encoded('gzip', (string) gzencode($text))]]);

    expect((string) new Client()->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe($text);
});

it('follows the maxCompressionRatio it is given', function (): void {
    $bomb = zeros(16 * 1_048_576 + 1);
    $server = TestServer::start([[encoded('gzip', $bomb)], [encoded('gzip', $bomb)], [encoded('gzip', $bomb)]]);

    expect(new Client(maxCompressionRatio: 5_000)->sendRequest(new Request('GET', $server->uri()))->getBody()->getSize())->toBe(16 * 1_048_576 + 1)
        ->and(new Client(maxCompressionRatio: null)->sendRequest(new Request('GET', $server->uri()))->getBody()->getSize())->toBe(16 * 1_048_576 + 1)
        ->and(fn() => new Client(maxCompressionRatio: 500)->sendRequest(new Request('GET', $server->uri())))
        ->toThrow(ResponseError::class, 'the maxCompressionRatio option of 500 times its compressed size');
});

it('leaves a body it does not decode to maxBodySize', function (): void {
    $bomb = zeros(2 * 1_048_576);
    $server = TestServer::start([[encoded('gzip', $bomb)], [encoded('br', str_repeat("\0", 2 * 1_048_576))]]);

    expect((string) new Client()->sendRequest(new Request('GET', $server->uri(), ['Accept-Encoding' => 'gzip']))->getBody())->toBe($bomb)
        ->and(new Client()->sendRequest(new Request('GET', $server->uri()))->getBody()->getSize())->toBe(2 * 1_048_576);
});

it('does not ask for compression on a range request', function (): void {
    $partial = substr((string) gzencode(str_repeat('a', 100)), 0, 10);
    $server = TestServer::start([[Reply::with("HTTP/1.1 206 Partial Content\r\nContent-Encoding: gzip\r\nContent-Length: 10\r\n\r\n" . $partial)]]);
    $response = new Client()->sendRequest(new Request('GET', $server->uri(), ['Range' => 'bytes=0-9']));

    expect((string) $response->getBody())->toBe($partial)
        ->and($server->received()[0])->not->toContain('Accept-Encoding');
});
