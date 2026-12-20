<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Http1\Framing;
use PsrComponents\Http\Client\Internal\Http1\FramingKind;
use PsrComponents\Http\Client\Internal\Http1\ResponseHead;
use PsrComponents\Http\Client\Internal\Http1\ResponseParser;
use PsrComponents\Http\Client\Tests\Http1\Corpus;

function headOf(string $bytes): ResponseHead
{
    $buffer = $bytes;
    $head = ResponseParser::head($buffer);

    expect($head)->not->toBeNull();

    return $head;
}

it('parses a response head and leaves the body in the buffer', function (): void {
    $buffer = "HTTP/1.1 201 Created\r\nContent-Type:  application/json \r\nContent-Length: 2\r\n\r\n{}";
    $head = ResponseParser::head($buffer);

    expect($head?->status)->toBe(201)
        ->and($head?->reason)->toBe('Created')
        ->and($head?->version)->toBe('1.1')
        ->and($head?->headers)->toBe(['Content-Type' => ['application/json'], 'Content-Length' => ['2']])
        ->and($buffer)->toBe('{}');
});

it('waits for the rest of a head fed one byte at a time', function (string $bytes): void {
    $buffer = '';
    $head = null;
    $length = strlen($bytes);

    for ($i = 0; $i < $length && $head === null; ++$i) {
        $buffer .= $bytes[$i];
        $head = ResponseParser::head($buffer);
    }

    $whole = $bytes;

    expect($head)->toEqual(ResponseParser::head($whole))
        ->and($buffer)->toBe('');
})->with(fn(): array => array_map(
    static fn(string $bytes): array => [substr($bytes, 0, strpos($bytes, "\r\n\r\n") + 4)],
    array_filter(Corpus::accepted(), static fn(string $bytes): bool => str_contains($bytes, "\r\n\r\n")),
));

it('keeps repeated fields as separate values under the first name it saw', function (): void {
    $head = headOf(Corpus::accepted()['cookies']);

    expect($head->headers['Set-Cookie'])->toBe(['a=1', 'b=2'])
        ->and($head->header('SET-COOKIE'))->toBe(['a=1', 'b=2'])
        ->and($head->header('missing'))->toBe([]);
});

it('reads a value with long runs of whitespace', function (): void {
    $value = 'a' . str_repeat(' ', 10_000) . "\tb";

    expect(headOf("HTTP/1.1 200 OK\r\nX-A: \t {$value}" . str_repeat(" \t", 5_000) . "\r\n\r\n")->header('x-a'))->toBe([$value])
        ->and(headOf("HTTP/1.1 200 OK\r\nX-Empty:" . str_repeat(' ', 10_000) . "\r\n\r\n")->header('x-empty'))->toBe(['']);
});

it('keeps obs-text bytes', function (): void {
    expect(headOf(Corpus::accepted()['obs-text'])->header('x-name'))->toBe(["caf\xe9"]);
});

it('knows when the connection stays open', function (string $bytes, bool $keepAlive): void {
    expect(headOf($bytes)->keepAlive())->toBe($keepAlive);
})->with([
    '1.1' => ["HTTP/1.1 200 OK\r\n\r\n", true],
    '1.1 close' => ["HTTP/1.1 200 OK\r\nConnection: Close\r\n\r\n", false],
    '1.1 close in a list' => ["HTTP/1.1 200 OK\r\nConnection: upgrade, close\r\n\r\n", false],
    '1.0' => ["HTTP/1.0 200 OK\r\n\r\n", false],
    '1.0 keep-alive' => ["HTTP/1.0 200 OK\r\nConnection: keep-alive\r\n\r\n", true],
]);

it('chooses the body framing', function (string $bytes, string $method, FramingKind $kind, int $length): void {
    $framing = Framing::forResponse(headOf($bytes), $method);

    expect($framing->kind)->toBe($kind)->and($framing->length)->toBe($length);
})->with([
    'HEAD' => ["HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\n", 'HEAD', FramingKind::None, 0],
    '1xx' => ["HTTP/1.1 100 Continue\r\n\r\n", 'GET', FramingKind::None, 0],
    '204' => ["HTTP/1.1 204 No Content\r\nContent-Length: 5\r\n\r\n", 'GET', FramingKind::None, 0],
    '304' => ["HTTP/1.1 304 Not Modified\r\nContent-Length: 5\r\n\r\n", 'GET', FramingKind::None, 0],
    'chunked' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n", 'GET', FramingKind::Chunked, 0],
    'length' => ["HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\n", 'GET', FramingKind::Length, 5],
    'until close' => ["HTTP/1.1 200 OK\r\n\r\n", 'GET', FramingKind::UntilClose, 0],
]);

it('rejects as soon as a limit is crossed', function (): void {
    $buffer = "HTTP/1.1 200 OK\r\nX-Big: " . str_repeat('a', 70_000);

    expect(fn(): ?ResponseHead => ResponseParser::head($buffer))->toThrow(\PsrComponents\Http\Client\Internal\Http1\Malformed::class, 'larger than 65536 bytes');

    $buffer = "HTTP/1.1 200 OK\r\n" . str_repeat("X-A: 1\r\n", 202);

    expect(fn(): ?ResponseHead => ResponseParser::head($buffer))->toThrow(\PsrComponents\Http\Client\Internal\Http1\Malformed::class, 'more than 200 header fields');

    $buffer = "HTTP/1.1 200 OK\n";

    expect(fn(): ?ResponseHead => ResponseParser::head($buffer))->toThrow(\PsrComponents\Http\Client\Internal\Http1\Malformed::class, 'bare CR or LF');
});
