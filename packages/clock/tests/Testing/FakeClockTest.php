<?php

declare(strict_types=1);

use PsrComponents\Clock\Exceptions\InvalidDuration;
use PsrComponents\Clock\Exceptions\InvalidTime;
use PsrComponents\Clock\Exceptions\InvalidTimezone;
use PsrComponents\Clock\Testing\AssertionFailed;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Clock\Testing\InvalidExpectation;

function sleptClock(float|int ...$sleeps): FakeClock
{
    $clock = new FakeClock('2026-01-01 09:00:00');

    foreach ($sleeps as $seconds) {
        $clock->sleep($seconds);
    }

    return $clock;
}

it('is frozen until moved', function (): void {
    $clock = new FakeClock('2026-01-01 09:00:00');

    expect($clock->now())->toEqual($clock->now())
        ->and($clock->now()->format('c'))->toBe('2026-01-01T09:00:00+00:00');
});

it('starts at the current time by default', function (): void {
    $before = new DateTimeImmutable();
    $clock = new FakeClock();
    $after = new DateTimeImmutable();

    expect($clock->now() >= $before)->toBeTrue()
        ->and($clock->now() <= $after)->toBeTrue()
        ->and($clock->timezone->getName())->toBe('UTC');
});

it('parses its start time in its own timezone', function (): void {
    $clock = new FakeClock('2026-01-01 09:00:00', 'Europe/Paris');

    expect($clock->now()->format('c'))->toBe('2026-01-01T09:00:00+01:00');
});

it('converts a start instant into its timezone', function (): void {
    $clock = new FakeClock(new DateTimeImmutable('2026-01-01 10:00:00', new DateTimeZone('Europe/Paris')));

    expect($clock->now()->format('c'))->toBe('2026-01-01T09:00:00+00:00');
});

it('accepts a timezone object', function (): void {
    $timezone = new DateTimeZone('Asia/Tokyo');

    expect(new FakeClock('2026-01-01 09:00:00', $timezone)->timezone)->toBe($timezone);
});

it('rejects an unknown timezone', function (): void {
    expect(fn() => new FakeClock(timezone: 'Mars/Olympus'))->toThrow(InvalidTimezone::class);
});

it('moves forward when it sleeps, without blocking', function (): void {
    $clock = new FakeClock('2026-01-01 09:00:00');
    $start = hrtime(true);
    $clock->sleep(1.5);

    expect($clock->now()->format('H:i:s.u'))->toBe('09:00:01.500000')
        ->and($clock->slept())->toBe([1.5])
        ->and(hrtime(true) - $start)->toBeLessThan(5_000_000);
});

it('records sleeps to the microsecond', function (): void {
    expect(sleptClock(0.0000001, 2)->slept())->toBe([0.0, 2.0]);
});

it('accumulates fractional seconds exactly', function (): void {
    $clock = new FakeClock('2026-01-01 09:00:00');
    $clock->advance(0.7);
    $clock->advance(0.5);

    expect($clock->now()->format('H:i:s.u'))->toBe('09:00:01.200000');
});

it('advances a year exactly', function (): void {
    $clock = new FakeClock('2026-01-01 09:00:00');
    $clock->advance(86400 * 365);

    expect($clock->now()->format('c'))->toBe('2027-01-01T09:00:00+00:00');
});

it('sleeps for long durations exactly', function (): void {
    $clock = new FakeClock('2026-01-01 09:00:00');
    $clock->sleep(10_000_000.5);

    expect($clock->now()->format('Y-m-d H:i:s.u'))->toBe('2026-04-27 02:46:40.500000')
        ->and($clock->slept())->toBe([10_000_000.5]);
});

it('advances to the largest supported duration', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00');
    $clock->advance(9_223_372_036_854);

    expect($clock->now()->format('Y-m-d H:i:s'))->toBe('294303-01-11 04:00:54');
});

it('records nothing when a sleep is rejected', function (): void {
    $clock = new FakeClock();

    expect(fn() => $clock->sleep(1e20))->toThrow(InvalidDuration::class, 'Cannot sleep for 1.0E+20 seconds.');
    expect($clock->slept())->toBe([]);
});

it('advances by an interval', function (): void {
    $clock = new FakeClock('2026-01-01 09:00:00');
    $clock->advance(new DateInterval('PT2H'));

    expect($clock->now()->format('H:i:s'))->toBe('11:00:00');
});

it('advances elapsed time across daylight saving', function (): void {
    $clock = new FakeClock('2026-03-08 01:30:00', 'America/New_York');
    $clock->advance(3600);

    expect($clock->now()->format('c'))->toBe('2026-03-08T03:30:00-04:00');
});

it('advances an interval across daylight saving as elapsed time', function (): void {
    $clock = new FakeClock('2026-03-08 01:30:00', 'America/New_York');
    $clock->advance(new DateInterval('PT1H'));

    expect($clock->now()->format('c'))->toBe('2026-03-08T03:30:00-04:00');
});

it('moves by elapsed time in any timezone and across any boundary', function (string $start, string $timezone, Closure $move, string $expected): void {
    $clock = new FakeClock($start, $timezone);
    $move($clock);

    expect($clock->now()->format('Y-m-d H:i:s.u P'))->toBe($expected)
        ->and($clock->now()->getTimezone()->getName())->toBe($clock->timezone->getName());
})->with([
    'microseconds carrying into the next second' => ['2026-01-01 00:00:59.750000', 'UTC', function (FakeClock $clock): void {
        $clock->sleep(0.5);
        $clock->sleep(0.5);
    }, '2026-01-01 00:01:00.750000 +00:00'],
    'into daylight saving time' => ['2026-03-08 01:59:59.500000', 'America/New_York', fn(FakeClock $clock) => $clock->sleep(1), '2026-03-08 03:00:00.500000 -04:00'],
    'through the repeated hour' => ['2026-11-01 01:59:59', 'America/New_York', fn(FakeClock $clock) => $clock->sleep(3600), '2026-11-01 01:59:59.000000 -05:00'],
    'into a half-hour daylight saving shift' => ['2026-10-04 01:59:59', 'Australia/Lord_Howe', fn(FakeClock $clock) => $clock->sleep(2), '2026-10-04 02:30:01.000000 +11:00'],
    'out of a half-hour daylight saving shift' => ['2026-04-05 01:59:59', 'Australia/Lord_Howe', fn(FakeClock $clock) => $clock->advance(2), '2026-04-05 02:00:01.000000 +10:30'],
    'a microsecond past midnight at +05:45' => ['2026-06-01 23:59:59.999999', 'Asia/Kathmandu', fn(FakeClock $clock) => $clock->advance(0.000001), '2026-06-02 00:00:00.000000 +05:45'],
    'a day and a half-second at a fixed offset' => ['2026-06-01 12:00:00', '+05:30', fn(FakeClock $clock) => $clock->sleep(86400.5), '2026-06-02 12:00:00.500000 +05:30'],
    'out of 1969 with microseconds' => ['1969-12-31 23:59:59.250000', 'UTC', fn(FakeClock $clock) => $clock->sleep(0.875), '1970-01-01 00:00:00.125000 +00:00'],
    'out of 1969 in a named zone' => ['1969-12-31 23:59:58.750000', 'Europe/London', fn(FakeClock $clock) => $clock->sleep(1.5), '1970-01-01 00:00:00.250000 +01:00'],
    'before the 32-bit epoch' => ['1901-12-13 20:45:52.000001', 'UTC', fn(FakeClock $clock) => $clock->advance(0.999999), '1901-12-13 20:45:53.000000 +00:00'],
    'past the 32-bit limit' => ['2038-01-19 03:14:07.999999', 'UTC', fn(FakeClock $clock) => $clock->sleep(0.000002), '2038-01-19 03:14:08.000001 +00:00'],
    'by an empty interval' => ['2026-01-01 00:00:00', 'UTC', fn(FakeClock $clock) => $clock->advance(new DateInterval('PT0S')), '2026-01-01 00:00:00.000000 +00:00'],
    'by negative zero' => ['2026-01-01 00:00:00.5', 'UTC', fn(FakeClock $clock) => $clock->advance(-0.0), '2026-01-01 00:00:00.500000 +00:00'],
]);

it('rejects a duration just outside the range without moving or recording', function (Closure $move, string $message): void {
    $clock = new FakeClock('2026-01-01 00:00:00.5');

    expect(fn() => $move($clock))->toThrow(InvalidDuration::class, $message)
        ->and($clock->now()->format('Y-m-d H:i:s.u'))->toBe('2026-01-01 00:00:00.500000')
        ->and($clock->slept())->toBe([]);
})->with([
    'an interval a microsecond backwards' => [function (FakeClock $clock): void {
        $interval = new DateInterval('PT0S');
        $interval->f = 0.000001;
        $interval->invert = 1;
        $clock->advance($interval);
    }, 'Cannot advance the clock by -1.0E-6 seconds. Pass a finite number of seconds from 0 to 9223372036854.'],
    'a sleep just below zero' => [fn(FakeClock $clock) => $clock->sleep(-0.0000001), 'Cannot sleep for -1.0E-7 seconds. Pass a finite number of seconds from 0 to 9223372036854.'],
    'a sleep just above the maximum' => [fn(FakeClock $clock) => $clock->sleep(9223372036854.5), 'Cannot sleep for 9223372036854.5 seconds. Pass a finite number of seconds from 0 to 9223372036854.'],
    'an advance one second above the maximum' => [fn(FakeClock $clock) => $clock->advance(9223372036855), 'Cannot advance the clock by 9223372036855 seconds. Pass a finite number of seconds from 0 to 9223372036854.'],
    'negative infinity' => [fn(FakeClock $clock) => $clock->sleep(-INF), 'Cannot sleep for -INF seconds. Pass a finite number of seconds from 0 to 9223372036854.'],
]);

it('does not record an advance as a sleep', function (): void {
    $clock = new FakeClock();
    $clock->advance(10);

    expect($clock->slept())->toBe([]);
});

it('rejects advancing backwards', function (): void {
    $clock = new FakeClock('2026-01-01 09:00:00');

    expect(fn() => $clock->advance(-1))->toThrow(InvalidDuration::class, 'Cannot advance the clock by -1 seconds.');
    expect($clock->now()->format('H:i:s'))->toBe('09:00:00')
        ->and($clock->slept())->toBe([]);
});

it('rejects advancing by a non-finite duration', function (): void {
    expect(fn() => new FakeClock()->advance(INF))->toThrow(InvalidDuration::class, 'Cannot advance the clock by INF seconds.');
});

it('rejects an inverted interval', function (): void {
    $interval = new DateInterval('PT90S');
    $interval->invert = 1;

    expect(fn() => new FakeClock()->advance($interval))->toThrow(InvalidDuration::class, 'Cannot advance the clock by -90 seconds.');
});

it('leaves earlier instants untouched', function (): void {
    $clock = new FakeClock('2026-01-01 09:00:00');
    $before = $clock->now();
    $clock->advance(60);

    expect($before->format('H:i:s'))->toBe('09:00:00');
});

it('can be set to any time, including the past', function (): void {
    $clock = new FakeClock('2026-01-01 09:00:00');
    $clock->set('2030-01-01 00:00:00');
    $later = $clock->now();
    $clock->set(new DateTimeImmutable('2020-06-01 12:00:00', new DateTimeZone('Europe/Paris')));

    expect($later->format('c'))->toBe('2030-01-01T00:00:00+00:00')
        ->and($clock->now()->format('c'))->toBe('2020-06-01T10:00:00+00:00');
});

it('forgets its sleeps on reset and keeps the time', function (): void {
    $clock = sleptClock(1.5);
    $clock->reset();

    expect($clock->slept())->toBe([])
        ->and($clock->now()->format('H:i:s.u'))->toBe('09:00:01.500000');
    $clock->assertNothingSlept();
});

it('counts a passing fake assertion as a PHPUnit assertion', function (): void {
    sleptClock(1)->assertSlept(1);
});

it('passes assertSlept when any sleep happened', function (): void {
    sleptClock(1.5, 2)->assertSlept();
    sleptClock(1.5, 2)->assertSlept(2);
    sleptClock(1.5, 2)->assertSlept(fn(float $seconds): bool => $seconds > 1, times: 2);
    sleptClock(2, 2)->assertSlept(2, times: 2);
    sleptClock(1.5, 2)->assertSlept(times: 2);
    sleptClock(1.5, 2)->assertNotSlept(3);
    sleptClock()->assertNothingSlept();
});

it('reports failed fake assertions with what actually happened', function (Closure $assertion, string $message): void {
    expect($assertion)->toThrow(AssertionFailed::class, $message);
})->with([
    'never slept' => [fn() => sleptClock()->assertSlept(), 'Expected the clock to sleep, but it never slept.'],
    'wrong duration' => [fn() => sleptClock(1.5, 2)->assertSlept(3), 'Expected a sleep of 3 seconds. Recorded sleeps: 1.5, 2.'],
    'no sleep for a duration' => [fn() => sleptClock()->assertSlept(3), 'Expected a sleep of 3 seconds. Recorded sleeps: none.'],
    'callback' => [
        fn() => sleptClock(1.5, 2)->assertSlept(fn(float $seconds): bool => $seconds > 5),
        'Expected a sleep matching the given callback. Recorded sleeps: 1.5, 2.',
    ],
    'count' => [fn() => sleptClock(1.5, 2)->assertSlept(2, times: 2), 'Expected 2 sleeps of 2 seconds, but found 1. Recorded sleeps: 1.5, 2.'],
    'unexpected sleep' => [fn() => sleptClock(1.5, 2)->assertNotSlept(2), 'Expected no sleep of 2 seconds, but found 1. Recorded sleeps: 1.5, 2.'],
    'unexpected callback' => [
        fn() => sleptClock(1.5, 2)->assertNotSlept(fn(float $seconds): bool => $seconds > 1),
        'Expected no sleep matching the given callback, but found 2. Recorded sleeps: 1.5, 2.',
    ],
    'sleep count' => [fn() => sleptClock(1.5)->assertSlept(times: 2), 'Expected 2 sleeps, but found 1. Recorded sleeps: 1.5.'],
    'single sleep count' => [fn() => sleptClock(1.5, 2)->assertSlept(times: 1), 'Expected 1 sleep, but found 2. Recorded sleeps: 1.5, 2.'],
    'single second' => [fn() => sleptClock(2)->assertSlept(1), 'Expected a sleep of 1 second. Recorded sleeps: 2.'],
    'any sleep' => [fn() => sleptClock(1.5, 2)->assertNothingSlept(), 'Expected the clock never to sleep. Recorded sleeps: 1.5, 2.'],
]);

it('reports a failed fake assertion as an AssertionError', function (): void {
    expect(fn() => sleptClock()->assertSlept())->toThrow(AssertionError::class);
});

it('rejects a start time it cannot read', function (): void {
    try {
        new FakeClock('garbage');
    } catch (InvalidTime $exception) {
        expect($exception->getMessage())
            ->toBe('Cannot read "garbage" as a time. Use a date and time DateTimeImmutable accepts, such as "2026-01-01 09:00:00".')
            ->and($exception->time)->toBe('garbage')
            ->and($exception->getPrevious())->not->toBeNull()
            ->and($exception)->toBeInstanceOf(InvalidArgumentException::class);

        return;
    }

    throw new RuntimeException('InvalidTime was not thrown.');
});

it('rejects an empty time instead of jumping to the real time', function (): void {
    $clock = new FakeClock('2026-01-01 09:00:00');

    expect(fn() => $clock->set(''))->toThrow(InvalidTime::class, 'Cannot read "" as a time.');
    expect(fn() => $clock->set('garbage'))->toThrow(InvalidTime::class);
    expect($clock->now()->format('c'))->toBe('2026-01-01T09:00:00+00:00');
});

it('adds a calendar day in its own timezone across daylight saving', function (): void {
    $clock = new FakeClock('2026-03-07 12:00:00', 'America/New_York');
    $clock->advance(new DateInterval('P1D'));

    expect($clock->now()->format('c'))->toBe('2026-03-08T12:00:00-04:00');
});

it('rejects invalid durations in assertions with an assertion message', function (): void {
    $clock = sleptClock(1);

    expect(fn() => $clock->assertSlept(-1))->toThrow(InvalidDuration::class, 'Cannot expect a sleep of -1 seconds.');
    expect(fn() => $clock->assertNotSlept(NAN))->toThrow(InvalidDuration::class, 'Cannot expect a sleep of NAN seconds.');
});

it('rejects a negative expected count', function (): void {
    try {
        sleptClock(1)->assertSlept(1, times: -1);
    } catch (InvalidExpectation $exception) {
        expect($exception->getMessage())->toBe('The expected number of sleeps must be zero or greater; got -1.')
            ->and($exception->expectation)->toBe('times')
            ->and($exception)->toBeInstanceOf(InvalidArgumentException::class);

        return;
    }

    throw new RuntimeException('InvalidExpectation was not thrown.');
});

it('rejects a match callback that returns something other than a bool', function (Closure $assertion, string $type): void {
    try {
        $assertion();
    } catch (InvalidExpectation $exception) {
        expect($exception->getMessage())->toBe("The match callback must return true or false; it returned {$type}.")
            ->and($exception->expectation)->toBe('match');

        return;
    }

    throw new RuntimeException('InvalidExpectation was not thrown.');
})->with([
    'assertSlept' => [fn() => sleptClock(2)->assertSlept(fn(float $seconds): int => 1), 'int'],
    'assertSlept with a count' => [fn() => sleptClock(2)->assertSlept(fn(float $seconds): ?bool => null, times: 1), 'null'],
    'assertNotSlept' => [fn() => sleptClock(2)->assertNotSlept(fn(float $seconds): int => 1), 'int'],
]);

it('treats an expected count of zero as no matching sleeps', function (): void {
    sleptClock(1)->assertSlept(2, times: 0);

    expect(fn() => sleptClock(2)->assertSlept(2, times: 0))
        ->toThrow(AssertionFailed::class, 'Expected 0 sleeps of 2 seconds, but found 1. Recorded sleeps: 2.');
});

it('writes small durations as decimals in failure messages', function (): void {
    expect(fn() => sleptClock(0.00001)->assertSlept(0.00002))
        ->toThrow(AssertionFailed::class, 'Expected a sleep of 0.00002 seconds. Recorded sleeps: 0.00001.');
});

it('records a sleep without moving time', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00');
    $clock->record(2.5);

    expect($clock->now()->format('H:i:s.u'))->toBe('00:00:00.000000')->and($clock->slept())->toBe([2.5]);
    $clock->assertSlept(2.5, times: 1);
});

it('records a sleep of zero seconds', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00');
    $clock->record(0);

    expect($clock->now()->format('H:i:s.u'))->toBe('00:00:00.000000')->and($clock->slept())->toBe([0.0]);
    $clock->assertSlept(0, times: 1);
});

it('rejects a recorded sleep that is not a duration', function (): void {
    expect(fn() => new FakeClock()->record(-1))->toThrow(InvalidDuration::class, 'Cannot sleep for -1 seconds.');
});
