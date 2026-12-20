<?php

declare(strict_types=1);

use PsrComponents\Clock\Exceptions\InvalidDuration;
use PsrComponents\Clock\Exceptions\InvalidTimezone;
use PsrComponents\Clock\SystemClock;

it('defaults to UTC', function (): void {
    $clock = new SystemClock();

    expect($clock->now()->getTimezone()->getName())->toBe('UTC')
        ->and($clock->timezone->getName())->toBe('UTC');
});

it('honours a timezone given by name', function (): void {
    $clock = new SystemClock('Europe/Paris');

    expect($clock->now()->getTimezone()->getName())->toBe('Europe/Paris')
        ->and($clock->timezone->getName())->toBe('Europe/Paris');
});

it('honours a timezone given as an object', function (): void {
    $timezone = new DateTimeZone('Europe/Paris');
    $clock = new SystemClock($timezone);

    expect($clock->now()->getTimezone()->getName())->toBe('Europe/Paris')
        ->and($clock->timezone)->toBe($timezone);
});

it('reports the current time', function (): void {
    $before = new DateTimeImmutable();
    $now = new SystemClock()->now();
    $after = new DateTimeImmutable();

    expect($now >= $before)->toBeTrue()->and($now <= $after)->toBeTrue();
});

it('rejects an unknown timezone', function (): void {
    try {
        new SystemClock('Mars/Olympus');
    } catch (InvalidTimezone $exception) {
        expect($exception->getMessage())
            ->toBe('Unknown timezone "Mars/Olympus". Use an identifier from DateTimeZone::listIdentifiers(), such as "UTC" or "Europe/Paris".')
            ->and($exception->timezone)->toBe('Mars/Olympus')
            ->and($exception->getPrevious())->not->toBeNull()
            ->and($exception)->toBeInstanceOf(InvalidArgumentException::class);

        return;
    }

    throw new RuntimeException('InvalidTimezone was not thrown.');
});

it('rejects an empty timezone', function (): void {
    expect(fn() => new SystemClock(''))->toThrow(InvalidTimezone::class, 'Unknown timezone "".');
});

it('sleeps for the requested duration', function (): void {
    $start = hrtime(true);
    new SystemClock()->sleep(0.01);

    expect(hrtime(true) - $start)->toBeGreaterThanOrEqual(10_000_000);
});

it('returns at once for every way of writing zero seconds', function (float|int $seconds): void {
    $start = hrtime(true);
    new SystemClock()->sleep($seconds);

    expect(hrtime(true) - $start)->toBeLessThan(5_000_000);
})->with(['int' => [0], 'float' => [0.0], 'negative zero' => [-0.0], 'below a nanosecond' => [1e-10]]);

it('still rejects a duration just below zero', function (): void {
    expect(fn() => new SystemClock()->sleep(-0.000001))->toThrow(InvalidDuration::class, 'Cannot sleep for -1.0E-6 seconds. Pass a finite number of seconds from 0 to 9223372036854.')
        ->and(fn() => new SystemClock()->sleep(-1))->toThrow(InvalidDuration::class)
        ->and(fn() => new SystemClock()->sleep(NAN))->toThrow(InvalidDuration::class);
});

it('sleeps for a duration that rounds up to a whole second', function (): void {
    $start = hrtime(true);
    new SystemClock()->sleep(0.9999999999);

    expect(hrtime(true) - $start)->toBeGreaterThanOrEqual(999_999_999);
});

it('resumes a sleep interrupted by a signal', function (): void {
    pcntl_async_signals(true);
    pcntl_signal(SIGALRM, static function (): void {});
    pcntl_alarm(1);

    $start = hrtime(true);
    new SystemClock()->sleep(1.5);
    $elapsed = hrtime(true) - $start;
    pcntl_signal(SIGALRM, SIG_DFL);

    expect($elapsed)->toBeGreaterThanOrEqual(1_500_000_000);
})->skip(!function_exists('pcntl_alarm'), 'Needs ext-pcntl to send a signal.');

it('sleeps across whole seconds', function (): void {
    $start = hrtime(true);
    new SystemClock()->sleep(1);

    expect(hrtime(true) - $start)->toBeGreaterThanOrEqual(1_000_000_000);
});
