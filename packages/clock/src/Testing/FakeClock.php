<?php

declare(strict_types=1);

namespace PsrComponents\Clock\Testing;

use Closure;
use DateInterval;
use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use Override;
use PsrComponents\Clock\Exceptions\InvalidDuration;
use PsrComponents\Clock\Exceptions\InvalidTime;
use PsrComponents\Clock\Internal\Duration;
use PsrComponents\Clock\Internal\Timezone;
use PsrComponents\Clock\Operation;
use PsrComponents\Clock\Testing\Internal\Assertions;
use PsrComponents\Clock\VirtualClock;

final class FakeClock implements VirtualClock
{
    /**
     * @var list<float>
     */
    private array $slept = [];

    public readonly DateTimeZone $timezone;

    private DateTimeImmutable $now;

    public function __construct(DateTimeImmutable|string $now = 'now', DateTimeZone|string $timezone = 'UTC')
    {
        $this->timezone = Timezone::from($timezone);
        $this->now = $this->instant($now);
    }

    #[Override]
    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    #[Override]
    public function sleep(float|int $seconds): void
    {
        $microseconds = self::microseconds($seconds, Operation::Sleep);
        $this->move($microseconds);
        $this->slept[] = (float) $microseconds / 1_000_000.0;
    }

    #[Override]
    public function advance(float|int|DateInterval $by): void
    {
        if (!$by instanceof DateInterval) {
            $this->move(self::microseconds($by, Operation::Advance));

            return;
        }

        $target = $this->now->add($by);

        if ($target < $this->now) {
            throw new InvalidDuration(round((float) $target->format('U.u') - (float) $this->now->format('U.u'), 6), Operation::Advance);
        }

        $this->now = $target;
    }

    #[Override]
    public function record(float|int $seconds): void
    {
        $this->slept[] = (float) self::microseconds($seconds, Operation::Sleep) / 1_000_000.0;
    }

    public function set(DateTimeImmutable|string $to): void
    {
        $this->now = $this->instant($to);
    }

    /**
     * @return list<float>
     */
    public function slept(): array
    {
        return $this->slept;
    }

    public function reset(): void
    {
        $this->slept = [];
    }

    public function assertSlept(float|int|Closure|null $match = null, ?int $times = null): void
    {
        if (null !== $times && $times < 0) {
            throw new InvalidExpectation('times', "The expected number of sleeps must be zero or greater; got {$times}.");
        }

        if (null === $match && null === $times) {
            if ([] === $this->slept) {
                Assertions::fail('Expected the clock to sleep, but it never slept.');
            }

            Assertions::pass();

            return;
        }

        $found = $this->count($match);

        if (null === $times) {
            if (0 === $found) {
                Assertions::fail('Expected a ' . self::describe($match) . '. ' . $this->recorded());
            }

            Assertions::pass();

            return;
        }

        if ($found !== $times) {
            $what = 1 === $times ? self::describe($match) : 'sleeps' . substr(self::describe($match), strlen('sleep'));
            Assertions::fail("Expected {$times} {$what}, but found {$found}. " . $this->recorded());
        }

        Assertions::pass();
    }

    public function assertNotSlept(float|int|Closure $match): void
    {
        $found = $this->count($match);

        if (0 !== $found) {
            Assertions::fail('Expected no ' . self::describe($match) . ", but found {$found}. " . $this->recorded());
        }

        Assertions::pass();
    }

    public function assertNothingSlept(): void
    {
        if ([] !== $this->slept) {
            Assertions::fail('Expected the clock never to sleep. ' . $this->recorded());
        }

        Assertions::pass();
    }

    private function instant(DateTimeImmutable|string $time): DateTimeImmutable
    {
        if ($time instanceof DateTimeImmutable) {
            return $time->setTimezone($this->timezone);
        }

        if ('' === trim($time)) {
            throw new InvalidTime($time);
        }

        try {
            return new DateTimeImmutable($time, $this->timezone)->setTimezone($this->timezone);
        } catch (DateMalformedStringException $exception) {
            throw new InvalidTime($time, $exception);
        }
    }

    private function move(int $microseconds): void
    {
        $micro = $this->now->getMicrosecond() + $microseconds % 1_000_000;
        $this->now = DateTimeImmutable::createFromTimestamp($this->now->getTimestamp() + intdiv($microseconds, 1_000_000) + intdiv($micro, 1_000_000))
            ->setMicrosecond($micro % 1_000_000)
            ->setTimezone($this->timezone);
    }

    private function count(float|int|Closure|null $match): int
    {
        if (null === $match) {
            return count($this->slept);
        }

        $found = 0;

        foreach ($this->slept as $seconds) {
            $matches = $match instanceof Closure
                ? self::matches($match, $seconds)
                : self::microseconds($match, Operation::Expect) === self::microseconds($seconds, Operation::Sleep);

            if ($matches) {
                ++$found;
            }
        }

        return $found;
    }

    private static function matches(Closure $match, float $seconds): bool
    {
        $result = $match($seconds);

        if (!is_bool($result)) {
            throw new InvalidExpectation('match', 'The match callback must return true or false; it returned ' . get_debug_type($result) . '.');
        }

        return $result;
    }

    private function recorded(): string
    {
        $sleeps = [] === $this->slept ? 'none' : implode(', ', array_map(self::seconds(...), $this->slept));

        return "Recorded sleeps: {$sleeps}.";
    }

    private static function describe(float|int|Closure|null $match): string
    {
        return match (true) {
            null === $match => 'sleep',
            $match instanceof Closure => 'sleep matching the given callback',
            default => sprintf('sleep of %s %s', self::seconds($match), 1.0 === (float) $match ? 'second' : 'seconds'),
        };
    }

    private static function seconds(float|int $seconds): string
    {
        return rtrim(rtrim(sprintf('%.6F', $seconds), '0'), '.');
    }

    private static function microseconds(float|int $seconds, Operation $operation): int
    {
        if ($seconds >= 0 && $seconds <= InvalidDuration::MAXIMUM_SECONDS) {
            return is_int($seconds) ? $seconds * 1_000_000 : (int) round($seconds * 1_000_000.0);
        }

        return (int) Duration::seconds($seconds, $operation);
    }
}
