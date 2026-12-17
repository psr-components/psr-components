<?php

declare(strict_types=1);

namespace PsrComponents\Clock;

use DateTimeImmutable;
use DateTimeZone;
use Override;
use PsrComponents\Clock\Exceptions\InvalidDuration;
use PsrComponents\Clock\Internal\Timezone;

final readonly class SystemClock implements SleepingClock
{
    public DateTimeZone $timezone;

    public function __construct(DateTimeZone|string $timezone = 'UTC')
    {
        $this->timezone = Timezone::from($timezone);
    }

    #[Override]
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', $this->timezone);
    }

    #[Override]
    public function sleep(float|int $seconds): void
    {
        if (!is_finite($seconds) || $seconds < 0) {
            throw new InvalidDuration((float) $seconds);
        }

        $seconds = (float) $seconds;
        $whole = floor($seconds);
        $nanoseconds = (int) round(($seconds - $whole) * 1_000_000_000.0);
        $whole = (int) $whole;

        if (0 === $whole && 0 === $nanoseconds) {
            return;
        }

        time_nanosleep($whole, $nanoseconds);
    }
}
