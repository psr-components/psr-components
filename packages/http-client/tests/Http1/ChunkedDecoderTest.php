<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Http1\ChunkedDecoder;
use PsrComponents\Http\Client\Internal\Http1\Malformed;

it('decodes chunks, ignores extensions and drops trailers', function (): void {
    $decoder = new ChunkedDecoder();

    expect($decoder->feed("5;name=v\r\nhello\r\n6\r\n world\r\n0\r\nX-Trailer: 1\r\n\r\nHTTP/1.1"))->toBe('hello world')
        ->and($decoder->done())->toBeTrue()
        ->and($decoder->rest())->toBe('HTTP/1.1');
});

it('decodes the same bytes fed one at a time', function (): void {
    $bytes = "A\r\n0123456789\r\n3\r\nabc\r\n0\r\n\r\n";
    $decoder = new ChunkedDecoder();
    $out = '';

    foreach (str_split($bytes) as $byte) {
        expect($decoder->done())->toBeFalse();
        $out .= $decoder->feed($byte);
    }

    expect($out)->toBe('0123456789abc')
        ->and($decoder->done())->toBeTrue()
        ->and($decoder->rest())->toBe('');
});

it('decodes the same bytes split in two at every offset', function (): void {
    $bytes = "5;name=v\r\nhello\r\n6\r\n world\r\n0\r\nX-Trailer: 1\r\n\r\nnext";

    foreach (range(0, strlen($bytes)) as $at) {
        $decoder = new ChunkedDecoder();
        $out = $decoder->feed(substr($bytes, 0, $at));
        $out .= $decoder->feed(substr($bytes, $at));

        expect([$out, $decoder->done(), $decoder->rest()])->toBe(['hello world', true, 'next']);
    }
});

it('decodes a feed of tiny chunks in linear time', function (): void {
    $time = static function (int $chunks): int {
        $bytes = str_repeat("1\r\na\r\n", $chunks) . "0\r\n\r\n";
        $fastest = PHP_INT_MAX;

        for ($run = 0; $run < 3; ++$run) {
            $decoder = new ChunkedDecoder();
            $started = hrtime(true);
            $out = $decoder->feed($bytes);
            $fastest = min($fastest, hrtime(true) - $started);

            expect($out)->toBe(str_repeat('a', $chunks))->and($decoder->done())->toBeTrue();
        }

        return max(1, $fastest);
    };

    expect($time(87_381) / $time(10_922))->toBeLessThan(24);
});

it('rejects as soon as it can tell', function (string $bytes, string $problem): void {
    expect(fn(): string => new ChunkedDecoder()->feed($bytes))->toThrow(\PsrComponents\Http\Client\Internal\Http1\Malformed::class, $problem);
})->with([
    'stray byte after data' => ["5\r\nhelloX", 'a chunk is not followed by CRLF'],
    'endless size line' => [str_repeat('a', 2_000), 'a chunk-size line is longer than 1024 bytes'],
    'endless trailers' => ["0\r\n" . str_repeat('a', 70_000), 'the trailer section is larger than 65536 bytes'],
    'bare LF in a trailer' => ["0\r\nX: 1\n", 'a trailer line ends with a bare LF'],
]);

it('reads chunk extensions as RFC 9112 writes them', function (string $line): void {
    $decoder = new ChunkedDecoder();

    expect($decoder->feed($line . "\r\nhello\r\n0\r\n\r\n"))->toBe('hello')
        ->and($decoder->done())->toBeTrue();
})->with([
    'no extension' => ['5'],
    'leading zeros' => ['0005'],
    'a name' => ['5;a'],
    'a token value' => ['5;a=b'],
    'several' => ['5;a=b;c;d=e'],
    'whitespace around ; and =' => ["5 ;\ta = b\t; c"],
    'a quoted value' => ['5;a="b c;d=e"'],
    'a quoted pair and obs-text' => ["5;a=\"\\\"x\x80\""],
]);

it('refuses a chunk-size line RFC 9112 forbids', function (string $line, string $problem): void {
    expect(fn(): string => new ChunkedDecoder()->feed($line . "\r\nhello\r\n0\r\n\r\n"))->toThrow(Malformed::class, $problem);
})->with([
    'a leading space' => [' 5', 'the chunk size " 5" is not hexadecimal'],
    'a leading tab' => ["\t5", 'is not hexadecimal'],
    'a trailing space' => ['5 ', 'has a malformed chunk extension'],
    'an empty extension' => ['5;', 'has a malformed chunk extension'],
    'a value without a name' => ['5;=b', 'has a malformed chunk extension'],
    'a space inside a token value' => ['5;a=b c', 'has a malformed chunk extension'],
    'an unterminated quoted value' => ['5;a="b', 'has a malformed chunk extension'],
    'a bare CR' => ["5;a\rb", 'has a malformed chunk extension'],
    'a NUL' => ["5;a=\0", 'has a malformed chunk extension'],
    'a control character in a quoted value' => ["5;a=\"\x01\"", 'has a malformed chunk extension'],
    'DEL in a name' => ["5;a\x7F", 'has a malformed chunk extension'],
]);

it('reads trailer fields as ResponseParser reads header fields', function (): void {
    $decoder = new ChunkedDecoder();

    expect($decoder->feed("5\r\nhello\r\n0\r\nX-Trailer: 1\r\nEmpty:\r\nTabbed:\ta\tb\r\n\r\nnext"))->toBe('hello')
        ->and($decoder->done())->toBeTrue()
        ->and($decoder->rest())->toBe('next');
});

it('refuses a trailer line that is not a valid field', function (string $line, string $problem): void {
    expect(fn(): string => new ChunkedDecoder()->feed("5\r\nhello\r\n0\r\n" . $line . "\r\n\r\n"))->toThrow(Malformed::class, $problem);
})->with([
    'no colon' => ['NoColon', 'the trailer line "NoColon" is not a valid field'],
    'a status line' => ['HTTP/1.1 200 OK', 'the trailer line "HTTP/1.1 200 OK" is not a valid field'],
    'an empty name' => [': v', 'is not a valid field'],
    'a space in the name' => ['X Y: v', 'is not a valid field'],
    'a space before the colon' => ['X : v', 'is not a valid field'],
    'an obs-fold' => [' folded', 'folds a trailer over two lines'],
    'a bare CR' => ["X: a\rb", 'the trailer X contains a control character'],
    'a NUL' => ["X: a\0b", 'the trailer X contains a control character'],
    'an escape' => ["X: \e[31m", 'the trailer X contains a control character'],
]);

it('keeps bytes fed after the end for the next response', function (): void {
    $decoder = new ChunkedDecoder();
    $decoder->feed("0\r\n\r\n");

    expect($decoder->feed('next'))->toBe('')
        ->and($decoder->rest())->toBe('next');
});
