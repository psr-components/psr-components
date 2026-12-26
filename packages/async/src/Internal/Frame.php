<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Closure;
use Fiber;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\ScopeClosed;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Scope;
use Throwable;

/** @internal */
final class Frame extends Waiter
{
    public ?Frame $outer = null;

    public ?Strand $firstChild = null;

    public ?Throwable $failure = null;

    public bool $cancelled = false;

    public bool $closed = false;

    public bool $joining = false;

    public int $children = 0;

    public bool $pulling = false;

    public bool $racing = false;

    public ?Strand $winner = null;

    public bool $pending = false;

    private bool $expired = false;

    private bool $timedOut = false;

    public function __construct(
        public readonly Loop $loop,
        public readonly Strand $owner,
        public readonly ?int $timeout,
        public readonly bool $shield,
    ) {}

    /**
     * @template T
     * @param Closure(Scope): T $body
     * @return ?T
     */
    public function run(Closure $body, Scope $scope): mixed
    {
        $owner = $this->owner;
        $outer = $owner->frame;
        $this->outer = $outer;
        $owner->frame = $this;

        $this->cancelled = $this->shield ? !$owner->fiber instanceof Fiber : $owner->cancelled;
        $owner->cancelled = $this->cancelled;

        if ($this->timeout !== null && !$this->cancelled) {
            $this->loop->deadline($this, $this->timeout);
        }

        $value = null;
        $cancelled = null;

        try {
            try {
                $value = $body($scope);
            } catch (Throwable $error) {
                if ($error instanceof Cancelled && $this->cancelled) {
                    $cancelled = $error;

                    if ($this->expired) {
                        $this->timedOut = true;
                    }
                } else {
                    $this->fail($error);
                }
            }

            $this->joining = true;

            while (($child = $this->firstChild) instanceof Strand) {
                if ($owner->fiber instanceof Fiber) {
                    $this->loop->join($owner);
                } else {
                    $child->cancel();
                    $child->run();
                }
            }
        } finally {
            $this->joining = false;
            $this->closed = true;

            if ($this->slot >= 0) {
                $this->loop->clear($this);
            } elseif ($this->pending) {
                $this->pending = false;
                --$owner->deadlines;
            }

            $owner->frame = $outer;
            $owner->cancelled = $outer instanceof self ? $outer->cancelled : $owner->halted;
        }

        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        if ($this->timedOut) {
            throw new TimedOut(($this->timeout ?? 0) / 1_000_000_000);
        }

        if ($cancelled instanceof Cancelled) {
            throw $cancelled;
        }

        return $value;
    }

    public function spawn(Closure $work): Strand
    {
        if ($this->closed) {
            throw new ScopeClosed();
        }

        return $this->loop->start($this, $work);
    }

    public function cancel(): void
    {
        if (!$this->cancelled && !$this->closed) {
            $this->cancelled = true;
            $this->cancelChildren();
            $this->owner->cancelFrames($this);
        }
    }

    /**
     * @param iterable<mixed, mixed> $work
     * @return array<array-key, Strand>
     */
    public function gather(iterable $work, ?int $limit): array
    {
        $strands = [];
        $position = 0;

        foreach ($work as $key => $item) {
            if (!$item instanceof Closure || (!is_int($key) && !is_string($key))) {
                throw is_int($key) || is_string($key) ? self::unusable($item, $position) : self::unkeyed($key, $position);
            }

            $strands[$key] = $this->loop->start($this, $item);

            if ($limit !== null) {
                $this->vacate($limit);
            }

            ++$position;
        }

        return $strands;
    }

    /** @param iterable<mixed, mixed> $work */
    public function race(iterable $work): void
    {
        $this->racing = true;
        $position = 0;

        try {
            foreach ($work as $item) {
                if (!$item instanceof Closure) {
                    throw self::unusable($item, $position);
                }

                $this->loop->start($this, $item);
                ++$position;
            }
        } catch (Cancelled $cancelled) {
            if (!$this->winner instanceof Strand) {
                throw $cancelled;
            }

            return;
        }

        if ($position === 0) {
            throw new InvalidOption('work', 'must hold at least one closure, since a race of nothing has no winner');
        }
    }

    public function cancelChildren(): void
    {
        for ($child = $this->firstChild; $child instanceof Strand; $child = $child->nextSibling) {
            $child->cancel();
        }
    }

    public function expire(): void
    {
        if (!$this->cancelled) {
            $this->expired = true;
            $this->cancel();
        }
    }

    public function leave(Strand $child): void
    {
        $previous = $child->previousSibling;
        $next = $child->nextSibling;

        if ($previous instanceof Strand) {
            $previous->nextSibling = $next;
        } else {
            $this->firstChild = $next;
        }

        if ($next instanceof Strand) {
            $next->previousSibling = $previous;
        }

        $child->previousSibling = null;
        $child->nextSibling = null;
        --$this->children;
        $error = $child->error;

        if ($error instanceof Throwable) {
            if ($child->cancelled && $error instanceof Cancelled) {
                if ($this->expired) {
                    $this->timedOut = true;
                }
            } elseif ($this->winner instanceof Strand) {
                $this->loop->drop($error);
            } else {
                $this->fail($error);
            }
        }

        if ($this->racing && !$this->winner instanceof Strand) {
            $this->winner = $child;
            $this->cancel();
        }

        if ($this->pulling || ($this->joining && !$this->firstChild instanceof Strand)) {
            $this->loop->wake($this->owner);
        }
    }

    private function vacate(int $limit): void
    {
        while ($this->children >= $limit) {
            $this->pulling = true;

            try {
                $this->loop->park();
            } finally {
                $this->pulling = false;
            }
        }
    }

    private static function unkeyed(mixed $key, int $position): InvalidOption
    {
        return new InvalidOption('work', sprintf('must have int or string keys, but the key at position %d (counting from 0) is %s; yield the item under an int or a string key, or with none', $position, get_debug_type($key)));
    }

    private static function unusable(mixed $item, int $position): InvalidOption
    {
        return new InvalidOption('work', sprintf('must hold only closures, but the item at position %d (counting from 0) is %s; pass a Closure, such as static fn() => ... or strlen(...)', $position, get_debug_type($item)));
    }

    private function fail(Throwable $error): void
    {
        if (!$this->failure instanceof Throwable) {
            $this->failure = $error;
            $this->cancel();

            return;
        }

        $this->loop->drop($error);
    }
}
