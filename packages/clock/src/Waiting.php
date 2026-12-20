<?php

declare(strict_types=1);

namespace PsrComponents\Clock;

use Closure;
use Fiber;
use Psr\Clock\ClockInterface;
use PsrComponents\Clock\Exceptions\InvalidDuration;
use PsrComponents\Clock\Internal\Duration;

final class Waiting
{
    private static ?Scheduler $current = null;

    private function __construct() {}

    /**
     * @template T
     * @param Closure(): T $task
     * @return T
     */
    public static function within(Scheduler $scheduler, Closure $task): mixed
    {
        $previous = self::$current;
        self::$current = $scheduler;

        try {
            return $task();
        } finally {
            self::$current = $previous;
        }
    }

    /**
     * @throws InvalidDuration
     */
    public static function wait(ClockInterface $clock, float|int $seconds): bool
    {
        $seconds = Duration::seconds($seconds, Operation::Wait);
        $fiber = Fiber::getCurrent();

        if (!$fiber instanceof Fiber) {
            $clock instanceof SleepingClock ? $clock->sleep($seconds) : usleep((int) round($seconds * 1_000_000.0));

            return true;
        }

        $scheduler = self::$current;

        if (!$scheduler instanceof Scheduler || !$scheduler->owns($fiber)) {
            return false;
        }

        if ($clock instanceof VirtualClock) {
            $clock->sleep($seconds);
            $scheduler->pass();

            return true;
        }

        $scheduler->sleep($seconds);

        return true;
    }
}
