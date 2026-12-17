<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Tests\Fixtures;

use Override;
use Psr\EventDispatcher\StoppableEventInterface;

final class StoppableOrder extends Order implements StoppableEventInterface
{
    private bool $stopped = false;

    public function stop(): void
    {
        $this->stopped = true;
    }

    #[Override]
    public function isPropagationStopped(): bool
    {
        return $this->stopped;
    }
}
