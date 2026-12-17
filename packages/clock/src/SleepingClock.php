<?php

declare(strict_types=1);

namespace PsrComponents\Clock;

use Psr\Clock\ClockInterface;
use PsrComponents\Clock\Exceptions\InvalidDuration;

interface SleepingClock extends ClockInterface
{
    /**
     * @throws InvalidDuration
     */
    public function sleep(float|int $seconds): void;
}
