<?php

declare(strict_types=1);

namespace PsrComponents\Async;

use Closure;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Queue;
use PsrComponents\Async\Internal\Strand;

final class Semaphore
{
    private int $permits;

    private readonly Queue $waiters;

    public function __construct(int $permits)
    {
        if ($permits < 1) {
            throw new InvalidOption('permits', sprintf('must be at least 1, not %d, or no task could ever hold one', $permits));
        }

        $this->permits = $permits;
        $this->waiters = new Queue();
    }

    /**
     * @template T
     * @param Closure(): T $body
     * @return T
     */
    public function hold(Closure $body): mixed
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(fn(): mixed => $this->hold($body));
        }

        $free = $this->permits > 0;

        if ($free) {
            --$this->permits;
        } else {
            $strand->loop->park($this->waiters);
        }

        try {
            if ($free) {
                $strand->loop->tick();
            }

            return $body();
        } finally {
            $next = $this->waiters->shift();

            if ($next instanceof Strand) {
                $next->loop->wake($next);
            } else {
                ++$this->permits;
            }
        }
    }
}
