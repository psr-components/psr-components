<?php

declare(strict_types=1);

namespace PsrComponents\Clock;

use Fiber;

interface Scheduler
{
    /**
     * @psalm-param Fiber $fiber
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
     */
    public function owns(Fiber $fiber): bool;

    public function sleep(float|int $seconds): void;

    public function pass(): void;
}
