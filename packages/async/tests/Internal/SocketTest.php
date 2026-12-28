<?php

declare(strict_types=1);

use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Socket;
use PsrComponents\Clock\Testing\FakeClock;

it('makes a deadline on the monotonic clock', function (): void {
    $before = hrtime(true);
    $until = Socket::deadline(5_000_000);
    $after = hrtime(true);

    expect(Socket::deadline(null))->toBeNull()
        ->and(Socket::deadline(0))->toBe(0)
        ->and($until)->toBeGreaterThanOrEqual($before + 5_000_000)->toBeLessThanOrEqual($after + 5_000_000)
        ->and(Socket::deadline(PHP_INT_MAX))->toBe(9_223_372_036_854_775_000);
});

it('makes a deadline on a loop\'s clock when it is given one', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00');
    $loop = new Loop($clock, null, 100_000_000);
    $clock->advance(2);

    expect(Socket::deadline(5_000, $loop))->toBe(2_000_005_000)
        ->and(Socket::deadline(null, $loop))->toBeNull()
        ->and(Socket::deadline(0, $loop))->toBe(0);
});
