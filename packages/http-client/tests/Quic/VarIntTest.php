<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\VarInt;

it('encodes variable-length integers in the shortest form', function (int $value, string $hex): void {
    expect(bin2hex(VarInt::encode($value)))->toBe($hex)
        ->and(VarInt::length($value))->toBe(intdiv(strlen($hex), 2));
})->with([
    [0, '00'],
    [37, '25'],
    [63, '3f'],
    [64, '4040'],
    [15_293, '7bbd'],
    [16_383, '7fff'],
    [16_384, '80004000'],
    [494_878_333, '9d7f3e7d'],
    [1_073_741_823, 'bfffffff'],
    [1_073_741_824, 'c000000040000000'],
    [151_288_809_941_952_652, 'c2197c5eff14e88c'],
    [4_611_686_018_427_387_903, 'ffffffffffffffff'],
]);

it('rejects integers a variable-length integer cannot hold', function (int $value): void {
    expect(static fn(): string => VarInt::encode($value))->toThrow(LogicException::class)
        ->and(static fn(): int => VarInt::length($value))->toThrow(LogicException::class);
})->with([-1, PHP_INT_MAX, 4_611_686_018_427_387_904]);

it('reads an integer once every byte of it has arrived and reports null before', function (int $value): void {
    $bytes = VarInt::encode($value);

    for ($cut = 0; $cut < strlen($bytes); ++$cut) {
        $offset = 0;

        expect(VarInt::read(substr($bytes, 0, $cut), $offset))->toBeNull()
            ->and($offset)->toBe(0);
    }

    $offset = 2;

    expect(VarInt::read('xx' . $bytes . 'yy', $offset))->toBe($value)
        ->and($offset)->toBe(2 + strlen($bytes));
})->with([0, 63, 64, 16_383, 16_384, 1_073_741_823, 1_073_741_824, 4_611_686_018_427_387_903]);

it('reads the integers of RFC 9000 Appendix A.1 and a longer encoding than the shortest', function (string $hex, int $value): void {
    $offset = 0;

    expect(VarInt::read((string) hex2bin($hex), $offset))->toBe($value)
        ->and($offset)->toBe(intdiv(strlen($hex), 2));
})->with([
    ['c2197c5eff14e88c', 151_288_809_941_952_652],
    ['9d7f3e7d', 494_878_333],
    ['7bbd', 15_293],
    ['25', 37],
    ['4025', 37],
]);
