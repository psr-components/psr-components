<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use PsrComponents\Clock\Exceptions\InvalidDuration;
use PsrComponents\Clock\Operation;
use PsrComponents\Clock\SleepingClock;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Clock\Testing\FakeClock;

dataset('clocks', [
    'system' => fn(): SleepingClock => new SystemClock(),
    'fake' => fn(): SleepingClock => new FakeClock(),
]);

it('implements PSR-20 and SleepingClock', function (Closure $make): void {
    expect($make())->toBeInstanceOf(ClockInterface::class)->toBeInstanceOf(SleepingClock::class);
})->with('clocks');

it('never moves backwards between calls', function (Closure $make): void {
    $clock = $make();
    $first = $clock->now();

    expect($clock->now() >= $first)->toBeTrue();
})->with('clocks');

it('rejects durations that are not finite and non-negative', function (Closure $make, float $seconds, string $shown): void {
    expect(fn() => $make()->sleep($seconds))->toThrow(
        InvalidDuration::class,
        "Cannot sleep for {$shown} seconds. Pass a finite number of seconds from 0 to 9223372036854.",
    );
})->with('clocks')->with([
    'negative' => [-1.0, '-1'],
    'not a number' => [NAN, 'NAN'],
    'infinite' => [INF, 'INF'],
    'negative infinite' => [-INF, '-INF'],
    'too large' => [1e20, '1.0E+20'],
    'just too large' => [9_223_372_036_855.0, '9223372036855'],
]);

it('exposes the rejected duration on the exception', function (Closure $make): void {
    try {
        $make()->sleep(-2.5);
    } catch (InvalidDuration $exception) {
        expect($exception->seconds)->toBe(-2.5)->and($exception->operation)->toBe(Operation::Sleep)->and($exception)->toBeInstanceOf(InvalidArgumentException::class);

        return;
    }

    throw new RuntimeException('InvalidDuration was not thrown.');
})->with('clocks');

it('returns at once for a zero-second sleep', function (Closure $make): void {
    $clock = $make();
    $start = hrtime(true);
    $clock->sleep(0);

    expect(hrtime(true) - $start)->toBeLessThan(5_000_000);
})->with('clocks');
