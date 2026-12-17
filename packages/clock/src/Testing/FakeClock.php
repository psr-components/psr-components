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
use PsrComponents\Clock\SleepingClock;
use PsrComponents\Clock\Testing\Internal\Assertions;

final class FakeClock implements SleepingClock
{
    /**
     * @var list<float>
     */
    public private(set) array $sleeps = [];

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
        $microseconds = self::microseconds($seconds, 'sleep');
        $this->move($microseconds);
        $this->sleeps[] = (float) $microseconds / 1_000_000.0;
    }

    public function advance(float|int|DateInterval $by): void
    {
        if (!$by instanceof DateInterval) {
            $this->move(self::microseconds($by, 'advance'));

            return;
        }

        $target = $this->now->add($by);
        $seconds = (float) $target->format('U.u') - (float) $this->now->format('U.u');

        if ($seconds < 0) {
            throw new InvalidDuration(round($seconds, 6), 'advance');
        }

        $this->now = $target;
    }

    public function set(DateTimeImmutable|string $to): void
    {
        $this->now = $this->instant($to);
    }

    public function assertSlept(float|int|Closure|null $match = null, ?int $times = null): void
    {
        if (null !== $times && $times < 0) {
            throw new InvalidExpectation($times);
        }

        if (null === $match && null === $times) {
            if ([] === $this->sleeps) {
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

    public function assertNeverSlept(): void
    {
        if ([] !== $this->sleeps) {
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
        $this->now = $this->now
            ->setTimezone(new DateTimeZone('UTC'))
            ->modify('+' . intdiv($microseconds, 1_000_000) . ' seconds')
            ->modify('+' . ($microseconds % 1_000_000) . ' microseconds')
            ->setTimezone($this->timezone);
    }

    private function count(float|int|Closure|null $match): int
    {
        if (null === $match) {
            return count($this->sleeps);
        }

        $found = 0;

        foreach ($this->sleeps as $seconds) {
            $matches = $match instanceof Closure
                ? true === $match($seconds)
                : self::microseconds($match, 'expect a sleep') === self::microseconds($seconds, 'sleep');

            if ($matches) {
                ++$found;
            }
        }

        return $found;
    }

    private function recorded(): string
    {
        $sleeps = [] === $this->sleeps ? 'none' : implode(', ', array_map(self::seconds(...), $this->sleeps));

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

    private static function microseconds(float|int $seconds, string $action): int
    {
        $valid = Duration::seconds($seconds, $action);

        return is_int($seconds) ? $seconds * 1_000_000 : (int) round($valid * 1_000_000.0);
    }
}
