<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\BodySink;
use PsrComponents\Http\Client\Internal\Decoder;
use PsrComponents\Http\Client\Internal\Http1\Malformed;
use PsrComponents\Http\Factory\HttpFactory;

/**
 * @param list<string> $pieces
 * @return array{string, ?string}
 */
function decodedPieces(string $coding, array $pieces): array
{
    $decoder = Decoder::for($coding);
    $out = '';
    $sink = static function (string $piece) use (&$out): void {
        $out .= $piece;
    };

    try {
        foreach ($pieces as $piece) {
            $decoder?->push($piece, $sink);
        }

        $decoder?->finish($sink);
    } catch (Malformed $malformed) {
        return [$out, $malformed->getMessage()];
    }

    return [$out, null];
}

/** @return list<list<string>> */
function everySplit(string $bytes): array
{
    $splits = [str_split($bytes)];

    foreach (range(0, strlen($bytes)) as $at) {
        $splits[] = [substr($bytes, 0, $at), substr($bytes, $at)];
    }

    return $splits;
}

beforeEach(function (): void {
    if (!extension_loaded('zlib')) {
        $this->markTestSkipped('Decompression needs ext-zlib.');
    }
});

it('decodes every member of a concatenated gzip body, however the bytes arrive', function (): void {
    $large = implode('', array_map(static fn(int $i): string => md5((string) $i), range(1, 300)));
    $body = (string) gzencode('hello') . (string) gzencode(' world') . (string) gzencode($large) . (string) gzencode('!');

    expect(strlen((string) gzencode($large)))->toBeGreaterThan(Decoder::SLICE);

    foreach (everySplit($body) as $pieces) {
        expect(decodedPieces('gzip', $pieces))->toBe(['hello world' . $large . '!', null]);
    }
});

it('rejects bytes after the end of the compressed stream, however the bytes arrive', function (string $coding, string $body, string $problem): void {
    $whole = decodedPieces($coding, [$body]);

    expect($whole[1])->toBe('the response body could not be decompressed: ' . $problem);

    foreach (everySplit($body) as $pieces) {
        expect(decodedPieces($coding, $pieces))->toBe($whole);
    }
})->with([
    'text after a gzip member' => ['gzip', (string) gzencode('hello') . 'JUNK', 'it has data after the end of the compressed stream'],
    'one byte after a gzip member' => ['gzip', (string) gzencode('hello') . "\x1f", 'it has data after the end of the compressed stream'],
    'zero padding after a gzip member' => ['gzip', (string) gzencode('hello') . "\0\0\0\0", 'it has data after the end of the compressed stream'],
    'a broken second member' => ['gzip', (string) gzencode('hello') . "\x1f\x8bJUNK", 'data error'],
    'a cut second member' => ['gzip', (string) gzencode('hello') . substr((string) gzencode(' world'), 0, 12), 'it ended before the compressed stream did'],
    'text after a zlib stream' => ['deflate', (string) gzcompress('hello') . 'X', 'it has data after the end of the compressed stream'],
    'a second zlib stream' => ['deflate', (string) gzcompress('hello') . (string) gzcompress(' world'), 'it has data after the end of the compressed stream'],
    'text after a raw deflate stream' => ['deflate', (string) gzdeflate('hello') . 'X', 'it has data after the end of the compressed stream'],
]);

it('applies the ratio guard across gzip members', function (): void {
    $member = (string) gzencode(str_repeat("\0", 1_048_576), 9);
    $sink = BodySink::open(new HttpFactory(), null, 100, Decoder::for('gzip'));

    expect(fn() => $sink->push(str_repeat($member, 40)))->toThrow(Malformed::class, 'maxCompressionRatio');
});

it('inflates a highly compressed body in bounded pieces', function (): void {
    $bomb = (string) gzencode(str_repeat("\0", 16 * 1024 * 1024), 9);
    $decoder = Decoder::for('gzip');
    $largest = 0;
    $total = 0;
    $sink = static function (string $piece) use (&$largest, &$total): void {
        $largest = max($largest, strlen($piece));
        $total += strlen($piece);
    };

    $decoder?->push($bomb, $sink);
    $decoder?->finish($sink);

    expect(strlen($bomb))->toBeLessThan(64 * 1024)
        ->and($total)->toBe(16 * 1024 * 1024)
        ->and($largest)->toBeLessThanOrEqual(Decoder::SLICE * 1032);
});
