<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Psr\Clock\ClockInterface;
use PsrComponents\Clock\SleepingClock;
use PsrComponents\Clock\Waiting;

/**
 * @internal
 */
final class Wait
{
    public static function for(ClockInterface $clock, float $seconds): void
    {
        if (Waiting::wait($clock, $seconds)) {
            return;
        }

        $clock instanceof SleepingClock ? $clock->sleep($seconds) : usleep(max(0, (int) round($seconds * 1_000_000.0)));
    }
}
