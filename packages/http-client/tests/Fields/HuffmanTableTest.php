<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Fields\Huffman;

/**
 * @param list<int> $codes
 * @param list<int> $lengths
 *
 * @return array{list<int>, array<int, true>}
 */
function huffmanDecodeTable(array $codes, array $lengths): array
{
    $child = [];
    $leaf = [-1];

    foreach ([...$codes, 0x3fffffff] as $symbol => $code) {
        $length = $lengths[$symbol] ?? 30;
        $node = 0;

        for ($bit = $length - 1; $bit >= 0; --$bit) {
            $edge = $node * 2 + (($code >> $bit) & 1);

            if (!isset($child[$edge])) {
                $child[$edge] = count($leaf);
                $leaf[] = -1;
            }

            $node = $child[$edge];
        }

        $leaf[$node] = $symbol;
    }

    $internal = [];

    foreach ($leaf as $node => $symbol) {
        if ($symbol === -1) {
            $internal[$node] = count($internal) << 4;
        }
    }

    $steps = [];

    foreach (array_keys($internal) as $from) {
        for ($nibble = 0; $nibble < 16; ++$nibble) {
            $node = $from;
            $emitted = 0;

            for ($bit = 3; $bit >= 0; --$bit) {
                $node = $child[$node * 2 + (($nibble >> $bit) & 1)];

                if ($leaf[$node] === 256) {
                    $emitted = -1;

                    break;
                }

                if ($leaf[$node] !== -1) {
                    $emitted = $leaf[$node] + 1;
                    $node = 0;
                }
            }

            $steps[] = $emitted < 0 ? -1 : ($emitted << 16) | $internal[$node];
        }
    }

    $accepting = [0 => true];
    $node = 0;

    for ($depth = 1; $depth <= 7; ++$depth) {
        $node = $child[$node * 2 + 1];
        $accepting[$internal[$node]] = true;
    }

    return [$steps, $accepting];
}

it('decodes with the table built from the code list of RFC 7541 Appendix B', function (): void {
    $huffman = new ReflectionClass(Huffman::class);
    $codes = $huffman->getConstant('CODES');
    $lengths = $huffman->getConstant('LENGTHS');

    expect($codes)->toBeArray()->toHaveCount(256)
        ->and($lengths)->toBeArray()->toHaveCount(256);

    /** @var list<int> $codes */
    /** @var list<int> $lengths */
    [$steps, $accepting] = huffmanDecodeTable($codes, $lengths);

    expect($huffman->getConstant('STEPS'))->toBe($steps)
        ->and($huffman->getConstant('ACCEPTING'))->toBe($accepting);
});
