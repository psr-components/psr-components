<?php

declare(strict_types=1);

namespace PsrComponents\Async;

use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Options;
use PsrComponents\Async\Internal\Queue;
use PsrComponents\Async\Internal\Strand;

final readonly class Condition
{
    /** @internal */
    public Queue $waiters;

    public function __construct()
    {
        $this->waiters = new Queue();
    }

    public function wait(float|int|null $timeout = null): bool
    {
        $nanoseconds = $timeout === null ? null : Options::nanoseconds('timeout', $timeout);
        $strand = Loop::strand();

        if ($strand instanceof Strand) {
            return $strand->loop->park($this->waiters, $nanoseconds) === $this->waiters;
        }

        return $this->outside($timeout);
    }

    public function wake(): void
    {
        $waiter = $this->waiters->shift();

        if ($waiter instanceof Strand) {
            $waiter->loop->wake($waiter, $this->waiters);
        }
    }

    public function wakeAll(): void
    {
        while (($waiter = $this->waiters->shift()) instanceof Strand) {
            $waiter->loop->wake($waiter, $this->waiters);
        }
    }

    private function outside(float|int|null $timeout): bool
    {
        return Loop::outside(fn(): bool => $this->wait($timeout));
    }
}
