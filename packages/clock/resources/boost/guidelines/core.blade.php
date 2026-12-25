@verbatim
## psr-components/clock

PSR-20 clocks for PHP 8.5. `SystemClock` reports UTC whatever `date.timezone` says and can sleep, and `FakeClock` never blocks: its `sleep()` moves its time forward and records the wait, so retry and expiry tests run instantly and can assert on every wait.

### Quickstart

<code-snippet name="Quickstart" lang="php">
use PsrComponents\Clock\SystemClock;

$clock = new SystemClock();
$now = $clock->now();
$clock->sleep(0.25);

$paris = new SystemClock('Europe/Paris');
</code-snippet>

Type your code against `ClockInterface`, or `SleepingClock` when it waits, and pass `SystemClock` in production.

### Usage

- `SleepingClock` extends PSR-20's `ClockInterface` with `sleep(float|int $seconds)`. Wait through it instead of calling `sleep()` or `usleep()`, so a `FakeClock` can skip the wait. Other psr-components packages wait through any clock that implements it.
- `SystemClock::sleep()` sleeps at least the time you ask, even when a signal interrupts it.
- A duration must be finite and from 0 to `InvalidDuration::MAXIMUM_SECONDS` (about 292,000 years). A clock of your own may throw `new InvalidDuration($seconds, Operation::Sleep)` for one it can't take.
- `Waiting::wait($clock, $seconds)` waits safely from code that may run in a fiber. Outside fibers it blocks; inside a fiber run by a `Scheduler` registered with `Waiting::within()`, it suspends only that fiber; inside any other fiber it returns `false` without waiting.
- Implement `VirtualClock`, which extends `SleepingClock`, only on a clock whose `sleep()` moves its own time instead of blocking, as `FakeClock` does. `advance($by)` moves time without recording a sleep, so a scheduler that overlaps sleeps can jump to the next timer. `record($seconds)` records a sleep for `assertSlept()` without moving time, so the scheduler can report each sleep it overlapped.

### Testing

<code-snippet name="Testing with FakeClock" lang="php">
use PsrComponents\Clock\Testing\FakeClock;

$clock = new FakeClock('2026-01-01 09:00:00');

$clock->sleep(2);
$clock->advance(new DateInterval('PT1H'));

expect($clock->now()->format('H:i:s'))->toBe('10:00:02');
$clock->assertSlept(2, times: 1);
$clock->assertNotSlept(fn(float $seconds): bool => $seconds > 5);
</code-snippet>

Time moves only through `sleep()`, `advance()` and `set()`, and only `sleep()` is recorded for `assertSlept()`, `assertNotSlept()` and `assertNothingSlept()`.

### Best practices

- Type your code against `Psr\Clock\ClockInterface` rather than psr-components classes, so any PSR-20 implementation can replace this one.
- In tests, use `PsrComponents\Clock\Testing\FakeClock` instead of a mock, and check what your code did with its `assert*()` methods.
- Catch the specific exceptions in `PsrComponents\Clock\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
