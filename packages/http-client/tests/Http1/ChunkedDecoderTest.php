<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Http1\ChunkedDecoder;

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

it('keeps bytes fed after the end for the next response', function (): void {
    $decoder = new ChunkedDecoder();
    $decoder->feed("0\r\n\r\n");

    expect($decoder->feed('next'))->toBe('')
        ->and($decoder->rest())->toBe('next');
});
