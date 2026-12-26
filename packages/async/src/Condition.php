<?php

declare(strict_types=1);

namespace PsrComponents\Async;

use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Queue;
use PsrComponents\Async\Internal\Strand;

final readonly class Condition
{
    private Queue $waiters;

    public function __construct()
    {
        $this->waiters = new Queue();
    }

    public function wait(): void
    {
        $strand = Loop::strand();

        if ($strand instanceof Strand) {
            $strand->loop->park($this->waiters);
        } else {
            Loop::outside(function (): void {
                $this->wait();
            });
        }
    }

    public function wake(): void
    {
        $waiter = $this->waiters->shift();

        if ($waiter instanceof Strand) {
            $waiter->loop->wake($waiter);
        }
    }

    public function wakeAll(): void
    {
        while (($waiter = $this->waiters->shift()) instanceof Strand) {
            $waiter->loop->wake($waiter);
        }
    }
}
