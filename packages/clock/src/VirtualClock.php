<?php

declare(strict_types=1);

namespace PsrComponents\Clock;

interface VirtualClock extends SleepingClock
{
    public function advance(float|int $by): void;

    public function record(float|int $seconds): void;
}
