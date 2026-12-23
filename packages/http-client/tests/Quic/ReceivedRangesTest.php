<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Php\ProtocolError;
use PsrComponents\Http\Client\Internal\Quic\Php\Reassembly;
use PsrComponents\Http\Client\Internal\Quic\Php\ReceivedRanges;

it('covers a prefix only once its ranges reach from zero to its end', function (): void {
    $ranges = new ReceivedRanges([]);

    expect($ranges->covers(0))->toBeTrue()
        ->and($ranges->covers(1))->toBeFalse();

    $ranges->add(4, 6);
    $ranges->add(0, 2);
    $ranges->add(3, 3);

    expect($ranges->covers(2))->toBeTrue()
        ->and($ranges->covers(3))->toBeFalse();

    $ranges->add(2, 3);

    expect($ranges->covers(3))->toBeTrue()
        ->and($ranges->covers(4))->toBeFalse();

    $ranges->add(1, 5);

    expect($ranges->covers(6))->toBeTrue()
        ->and($ranges->covers(7))->toBeFalse();
});

it('seeds from sorted ranges, merging the ones that touch or overlap, without a cap', function (): void {
    $seed = [[0, 0], [0, 2], [2, 4], [3, 5]];

    for ($i = 0; $i < Reassembly::MAX_SEGMENTS; ++$i) {
        $seed[] = [2 * $i + 6, 2 * $i + 7];
    }

    $ranges = new ReceivedRanges($seed);

    expect($ranges->covers(5))->toBeTrue()
        ->and($ranges->covers(6))->toBeFalse();
    expect(static fn() => $ranges->add(2 * Reassembly::MAX_SEGMENTS + 6, 2 * Reassembly::MAX_SEGMENTS + 7))->toThrow(ProtocolError::class);

    $ranges->add(5, 6);

    expect($ranges->covers(7))->toBeTrue();
});

it('takes a duplicate, a range that grows one range and a range that joins several at the cap', function (): void {
    $ranges = new ReceivedRanges([]);

    for ($i = 0; $i < Reassembly::MAX_SEGMENTS; ++$i) {
        $ranges->add(4 * $i + 1, 4 * $i + 2);
    }

    $ranges->add(4001, 4002);
    $ranges->add(4000, 4003);
    $ranges->add(0, 1);

    expect($ranges->covers(2))->toBeTrue()
        ->and($ranges->covers(3))->toBeFalse();

    $ranges->add(1, 13);

    expect($ranges->covers(14))->toBeTrue()
        ->and($ranges->covers(15))->toBeFalse();
    expect(static fn() => $ranges->add(4 * Reassembly::MAX_SEGMENTS + 1, 4 * Reassembly::MAX_SEGMENTS + 2))->not->toThrow(ProtocolError::class);
    expect(static fn() => $ranges->add(4 * Reassembly::MAX_SEGMENTS + 4, 4 * Reassembly::MAX_SEGMENTS + 5))->not->toThrow(ProtocolError::class);
    expect(static fn() => $ranges->add(4 * Reassembly::MAX_SEGMENTS + 7, 4 * Reassembly::MAX_SEGMENTS + 8))->not->toThrow(ProtocolError::class);
    expect(static fn() => $ranges->add(4 * Reassembly::MAX_SEGMENTS + 10, 4 * Reassembly::MAX_SEGMENTS + 11))->toThrow(ProtocolError::class);
});
