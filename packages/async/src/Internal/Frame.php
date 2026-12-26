<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Closure;
use Fiber;
use PsrComponents\Async\Exceptions\Cancelled;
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
        $error = $child->error;

        if ($error instanceof Throwable) {
            if (!$child->cancelled || !$error instanceof Cancelled) {
                $this->fail($error);
            } elseif ($this->expired) {
                $this->timedOut = true;
            }
        }

        if ($this->joining && !$this->firstChild instanceof Strand) {
            $this->loop->wake($this->owner);
        }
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
