# psr-components/clock

**A PSR-20 clock for PHP 8.5, with a fake that makes time-dependent code instant and deterministic to test.**

Code that reads the time or waits is the hardest code to test. Token expiry, retry backoff, rate limits and cache TTLs all depend on a clock, and a test that uses the real one is slow (it sleeps) and flaky (the second ticks over mid-assertion). This package gives you a production clock that does exactly what PSR-20 asks, plus `FakeClock`: a clock you control, that never blocks and records every wait so you can assert on it.

It's part of [psr-components](https://github.com/psr-components/psr-components), a suite of lightning-fast PSR implementations for modern PHP applications.

- [Installation](#installation)
- [Quickstart](#quickstart)
- [Core concepts](#core-concepts)
- [Testing](#testing)
- [Errors](#errors)
- [Next steps](#next-steps)

## Installation

```bash
composer require psr-components/clock
```

Requires PHP 8.5 or newer. The package has one dependency, `psr/clock`, and declares `psr/clock-implementation`, so libraries that ask for "any PSR-20 clock" accept it.

## Quickstart

Depend on the PSR-20 interface in your code, and pass in `SystemClock` in production:

```php
use Psr\Clock\ClockInterface;
use PsrComponents\Clock\SystemClock;

final readonly class SessionStore
{
    public function __construct(private ClockInterface $clock) {}

    public function isExpired(DateTimeImmutable $expiresAt): bool
    {
        return $this->clock->now() >= $expiresAt;
    }
}

$sessions = new SessionStore(new SystemClock());
```

`new SystemClock()` works with no configuration. It reports time in UTC unless you pass a timezone.

## Core concepts

### UTC by default

PSR-20 doesn't say which timezone `now()` returns, and clocks that follow PHP's `date.timezone` setting return different answers on different servers. `SystemClock` and `FakeClock` both default to UTC, so the same code gives the same answer everywhere. Pass a timezone when you want local time:

```php
use PsrComponents\Clock\SystemClock;

$clock = new SystemClock('Europe/Paris');

echo $clock->now()->format('H:i T');
echo $clock->timezone->getName();
```

### Sleeping through the clock

PSR-20 only has `now()`. This package adds `SleepingClock`, which extends PSR-20's `ClockInterface` with one method, `sleep(float|int $seconds)`. Both clocks implement it.

Code that waits (a retry loop, a rate limiter) should wait through the clock instead of calling `sleep()` or `usleep()` directly. In production `SystemClock` really sleeps, for at least the time you ask even when a signal interrupts it; in tests `FakeClock` moves its time forward and returns at once. The other psr-components packages accept any `ClockInterface`, and when the clock you give them is also a `SleepingClock`, every wait they make goes through it.

```php
use Psr\Clock\ClockInterface;
use PsrComponents\Clock\SleepingClock;

final readonly class Backoff
{
    public function __construct(private ClockInterface $clock) {}

    public function wait(int $attempt): void
    {
        $seconds = 2 ** ($attempt - 1);

        if ($this->clock instanceof SleepingClock) {
            $this->clock->sleep($seconds);

            return;
        }

        usleep($seconds * 1_000_000);
    }
}
```

### Waiting inside fibers

A blocking wait inside a fiber stops every other fiber its scheduler runs. `Waiting::wait(ClockInterface $clock, float|int $seconds)` waits the right way wherever it is called, and returns whether it waited:

- Outside any fiber it blocks, through the clock's `sleep()` when the clock is a `SleepingClock`, and returns `true`.
- Inside a fiber run by a registered `Scheduler`, it suspends only that fiber and returns `true`. With a `VirtualClock` such as `FakeClock`, it moves the clock forward and lets the scheduler's other fibers run once.
- Inside a fiber that no registered scheduler runs, it returns `false` without waiting, because blocking would freeze that fiber's event loop. The caller decides what to do instead.

`VirtualClock` extends `SleepingClock` and adds no methods. It marks a clock whose `sleep()` moves its own time forward instead of blocking, and `FakeClock` implements it. Inside a fiber run by a registered `Scheduler`, waits go to the scheduler for any clock that isn't a `VirtualClock`, so that clock's own `sleep()` isn't called there; outside fibers, `Waiting` calls it as usual. Implement `VirtualClock` only on a clock that never blocks.

A scheduler implements `Scheduler` (`owns()`, `sleep(float|int $seconds)` and `pass()`) and runs its fibers inside `Waiting::within($scheduler, $task)`. `Client::concurrently()` in psr-components/http-client registers itself this way, so retries and cache waits inside a batch hold back only their own request.

```php
use PsrComponents\Clock\SystemClock;
use PsrComponents\Clock\Waiting;

$waited = Waiting::wait(new SystemClock(), 0.05);
```

### Performance

The benchmarks compare each clock with its symfony/clock 8.2 counterpart, both in UTC: `SystemClock` with `NativeClock`, and `FakeClock` with `MockClock`. CI fails a change that makes `SystemClock` take more than 1.10 times Symfony's time on either `now()` row. It reports `sleep(0)` without gating, because both clocks return in about 27 ns, too close to the timer's resolution for a stable ratio, and the fake rows too, because test doubles' speed matters only in tests. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, Linux on Apple silicon), on 2026-12-20:

| Operation | psr-components | Symfony |
|---|---|---|
| `now()` | 0.15 μs | 0.22 μs |
| `now()`, formatted as RFC 3339 | 0.34 μs | 0.42 μs |
| `sleep(0)` | 0.03 μs | 0.03 μs |
| `now()` on the fake | 0.04 μs | 0.07 μs |
| `sleep(0.25)` on the fake | 0.35 μs | 0.39 μs |
| Moving the fake an hour forward: `advance(new DateInterval('PT1H'))` and `modify('+1 hour')` | 0.16 μs | 0.29 μs |

## Testing

`FakeClock` starts at a time you choose (or the current time) and stays there until you move it. Time moves only when you call `advance()`, `set()` or `sleep()`, so every test sees exactly the times it expects.

### Expiring an access token

```php
use PsrComponents\Clock\Testing\FakeClock;

it('refreshes the access token once it expires', function (): void {
    $clock = new FakeClock('2026-01-01 09:00:00');
    $tokens = new AccessTokenCache($clock, lifetime: 3600);

    $first = $tokens->token();
    $clock->advance(3600);

    expect($tokens->token())->not->toBe($first);
});
```

`advance()` takes seconds (fractions included, to the microsecond) or a `DateInterval`. Seconds are always real elapsed time, so advancing 3600 seconds across a daylight-saving change in `America/New_York` lands one real hour later. A `DateInterval` behaves exactly as it does with `DateTimeImmutable::add()` in the clock's timezone: `PT1H` is one elapsed hour, while `P1D` is the same wall-clock time tomorrow, even across a daylight-saving change. `set()` jumps to any time, including the past, for testing clock skew.

### Asserting on waits

Every `sleep()` is recorded, and nothing blocks. A retry test that would take seven seconds on a real clock runs in microseconds:

```php
use PsrComponents\Clock\Testing\FakeClock;

it('backs off exponentially between attempts', function (): void {
    $clock = new FakeClock();
    $backoff = new Backoff($clock);

    $backoff->wait(1);
    $backoff->wait(2);
    $backoff->wait(3);

    $clock->assertSlept(1);
    $clock->assertSlept(2);
    $clock->assertSlept(4);
    $clock->assertSlept(times: 3);
    $clock->assertNotSlept(fn(float $seconds): bool => $seconds > 4);
});
```

| Assertion | Passes when |
|---|---|
| `assertSlept()` | the clock slept at least once |
| `assertSlept(2)` | at least one sleep lasted exactly 2 seconds |
| `assertSlept(fn (float $s) => $s > 1)` | at least one sleep matches the callback |
| `assertSlept(2, times: 3)` | exactly three sleeps lasted 2 seconds |
| `assertNotSlept(2)` | no sleep lasted 2 seconds |
| `assertNothingSlept()` | the clock never slept |

A callback receives each sleep in seconds and must return `true` or `false`; anything else throws `InvalidExpectation`, which lives in `PsrComponents\Clock\Testing`. `FakeClock::slept()` returns every sleep in order, in seconds as floats, and `FakeClock::reset()` forgets them and keeps the current time.

When an assertion fails, the message shows what actually happened:

```text
Expected a sleep of 3 seconds. Recorded sleeps: 1, 2, 4.
```

The assertions work in PHPUnit and Pest with no extra setup, and without this package depending on either. A failed assertion throws `PsrComponents\Clock\Testing\AssertionFailed`, a subclass of PHP's `AssertionError`, which test runners report as a test failure. A passing one counts toward the test's assertions, so a test that only checks the clock is never flagged as risky.

## Errors

| Exception | Extends | Thrown when | Context |
| --- | --- | --- | --- |
| `InvalidDuration` | `InvalidArgumentException` | `sleep()`, `advance()`, `Waiting::wait()`, `assertSlept()` or `assertNotSlept()` gets a negative, infinite or `NAN` duration, or one longer than `InvalidDuration::MAXIMUM_SECONDS` (about 292,000 years) | `InvalidDuration::$seconds`, the rejected value, and `InvalidDuration::$operation`, the call that rejected it: `Operation::Sleep`, `Operation::Wait`, `Operation::Advance`, or `Operation::Expect` for an assertion's expected duration |
| `InvalidTime` | `InvalidArgumentException` | `FakeClock` gets a start time or `set()` value it can't read, including an empty string | `InvalidTime::$time` |
| `InvalidTimezone` | `InvalidArgumentException` | a timezone name PHP doesn't know; the message points you to `DateTimeZone::listIdentifiers()` | `InvalidTimezone::$timezone` |
| `InvalidExpectation` | `InvalidArgumentException` | `assertSlept()` gets a negative `times`, or a callback passed to `assertSlept()` or `assertNotSlept()` returns something other than a bool | `InvalidExpectation::$expectation`: `times` or `match` |
| `AssertionFailed` | `AssertionError` | a `FakeClock` assertion fails | the message lists every recorded sleep |

`InvalidDuration`, `InvalidTime` and `InvalidTimezone` live in `PsrComponents\Clock\Exceptions`; `InvalidExpectation` and `AssertionFailed` live in `PsrComponents\Clock\Testing`. Every message says what was rejected. The package throws the exceptions in `PsrComponents\Clock\Exceptions` itself, so their constructors are marked `@internal` and aren't part of the public API, except `InvalidDuration`'s: a `SleepingClock` or `VirtualClock` of your own throws `InvalidDuration` for a duration it can't take, and may construct it with the duration and an `Operation`: `throw new InvalidDuration($seconds, Operation::Sleep)`, where `Operation::Sleep` is the default.

```php
use PsrComponents\Clock\Exceptions\InvalidTimezone;
use PsrComponents\Clock\SystemClock;

try {
    $clock = new SystemClock($_ENV['APP_TIMEZONE'] ?? 'UTC');
} catch (InvalidTimezone $exception) {
    error_log("Falling back to UTC: {$exception->getMessage()}");
    $clock = new SystemClock();
}
```

## Next steps

- Read the [PSR-20 specification](https://www.php-fig.org/psr/psr-20/) for the full interface contract.
- Read the [psr-components overview](https://github.com/psr-components/psr-components) for the rest of the suite.
- Read the [changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) for what each release changed.
- Report problems or ask questions in the [monorepo issue tracker](https://github.com/psr-components/psr-components/issues), and report a security vulnerability privately as the [security policy](https://github.com/psr-components/psr-components/security/policy) describes.

---

Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE), at your option.
