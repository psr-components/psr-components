<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Fiber;
use Psr\Clock\ClockInterface;
use PsrComponents\Clock\SleepingClock;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Http\Client\Internal\Io\Loop;

final class Wait
{
    public static function for(ClockInterface $clock, float $seconds): void
    {
        $loop = Loop::active();

        if (!$loop instanceof Loop || !Fiber::getCurrent() instanceof Fiber) {
            $clock instanceof SleepingClock ? $clock->sleep($seconds) : usleep(max(0, (int) round($seconds * 1_000_000.0)));

            return;
        }

        if ($clock instanceof SleepingClock && !$clock instanceof SystemClock) {
            $clock->sleep($seconds);
            $loop->pass();

            return;
        }

        $loop->sleep($seconds);
    }
}
