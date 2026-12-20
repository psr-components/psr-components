<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Tests\Fixtures;

use Override;
use Psr\EventDispatcher\StoppableEventInterface;

final class StoppableOrder extends Order implements StoppableEventInterface
{
    public int $checks = 0;

    private bool $stopped = false;

    public function stop(): void
    {
        $this->stopped = true;
    }

    #[Override]
    public function isPropagationStopped(): bool
    {
        ++$this->checks;

        return $this->stopped;
    }
}
