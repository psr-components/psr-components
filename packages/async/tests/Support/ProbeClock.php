<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use DateTimeImmutable;
use Override;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Clock\VirtualClock;

final class ProbeClock implements VirtualClock
{
    public ?Closure $probe = null;

    public function __construct(public readonly FakeClock $clock = new FakeClock('2026-01-01 00:00:00')) {}

    #[Override]
    public function now(): DateTimeImmutable
    {
        if ($this->probe instanceof Closure) {
            ($this->probe)();
        }

        return $this->clock->now();
    }

    #[Override]
    public function sleep(float|int $seconds): void
    {
        $this->clock->sleep($seconds);
    }

    #[Override]
    public function advance(float|int $by): void
    {
        $this->clock->advance($by);
    }

    #[Override]
    public function record(float|int $seconds): void
    {
        $this->clock->record($seconds);
    }
}
