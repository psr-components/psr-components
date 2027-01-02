# psr-components/clock

**PSR-20 clocks for PHP 8.5, with a fake that makes every wait instant.** `SystemClock` reports UTC whatever `date.timezone` says, and can sleep. `FakeClock` never blocks: its `sleep()` moves its time forward and records the wait.

- **Tests that do not wait.** Retry and expiry tests run at once, and `assertSlept()` checks every wait.
- **One clock for the suite.** Other psr-components packages wait through any clock that implements `SleepingClock`, so one `FakeClock` controls time in all of them.
- **Fast.** `SystemClock::now()` takes 0.15 μs, against 0.22 μs for symfony/clock's `NativeClock` ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#clock)).

## Installation

```bash
composer require psr-components/clock
```

## Quickstart

```php
use PsrComponents\Clock\SystemClock;

$clock = new SystemClock();
$now = $clock->now();
$clock->sleep(0.25);

$paris = new SystemClock('Europe/Paris');
```

Type your code against `ClockInterface`, or `SleepingClock` when it waits, and pass `SystemClock` in production.

## Usage

- `SleepingClock` extends PSR-20's `ClockInterface` with `sleep(float|int $seconds)`. Wait through it instead of `sleep()` or `usleep()`, so a `FakeClock` can skip the wait.
- `SystemClock::sleep()` sleeps at least the time you ask, even when a signal interrupts it.
- A duration must be finite and from 0 to `InvalidDuration::MAXIMUM_SECONDS` (about 292,000 years). A clock of your own may throw `new InvalidDuration($seconds, Operation::Sleep)` for one it can't take.
- `Waiting::wait($clock, $seconds)` waits from code that may run in a fiber. Outside a fiber, it blocks. In a fiber run by a `Scheduler` registered with `Waiting::within()`, it suspends only that fiber. In any other fiber, it returns `false` and doesn't wait.
- Implement `VirtualClock`, which extends `SleepingClock`, only on a clock whose `sleep()` moves its own time instead of blocking, as `FakeClock`'s does. A scheduler that overlaps sleeps calls `advance($by)` to move time without a recorded sleep, and `record($seconds)` to record a sleep for `assertSlept()` without moving time.

## Testing

```php
use PsrComponents\Clock\Testing\FakeClock;

$clock = new FakeClock('2026-01-01 09:00:00');

$clock->sleep(2);
$clock->advance(new DateInterval('PT1H'));

expect($clock->now()->format('H:i:s'))->toBe('10:00:02');
$clock->assertSlept(2, times: 1);
$clock->assertNotSlept(fn(float $seconds): bool => $seconds > 5);
```

Time moves only through `sleep()`, `advance()` and `set()`. The fake records only `sleep()` for `assertSlept()`, `assertNotSlept()` and `assertNothingSlept()`. A failed assertion throws `Testing\AssertionFailed`, an `AssertionError`. A negative `times` or a closure that doesn't return a bool throws `Testing\InvalidExpectation`.

## Errors

| Exception         | Thrown when                                         |
| ----------------- | --------------------------------------------------- |
| `InvalidDuration` | a duration is negative, infinite, `NAN` or too long |
| `InvalidTime`     | `FakeClock` gets a time it can't read               |
| `InvalidTimezone` | a timezone name PHP doesn't know                    |

All three extend `InvalidArgumentException`.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/clock/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
