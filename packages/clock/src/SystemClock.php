<?php

declare(strict_types=1);

namespace PsrComponents\Clock;

use DateTimeImmutable;
use DateTimeZone;
use Override;
use PsrComponents\Clock\Internal\Duration;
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
        if (0 === $seconds || 0.0 === $seconds) {
            return;
        }

        $seconds = Duration::seconds($seconds, Operation::Sleep);
        $whole = (int) floor($seconds);
        $nanoseconds = (int) round(($seconds - (float) $whole) * 1_000_000_000.0);

        if ($nanoseconds >= 1_000_000_000) {
            ++$whole;
            $nanoseconds -= 1_000_000_000;
        }

        if (0 === $whole && 0 === $nanoseconds) {
            return;
        }

        while (is_array($remaining = time_nanosleep($whole, $nanoseconds))) {
            $whole = intval($remaining['seconds']);
            $nanoseconds = intval($remaining['nanoseconds']);
        }
    }
}
