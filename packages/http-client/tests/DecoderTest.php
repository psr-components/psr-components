<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Decoder;

beforeEach(function (): void {
    if (!extension_loaded('zlib')) {
        $this->markTestSkipped('Decompression needs ext-zlib.');
    }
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
