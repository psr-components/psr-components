<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Closure;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ScopeClosed;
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

    private bool $joining = false;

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
        $this->outer = $owner->frame;
        $owner->frame = $this;
        $value = null;

        try {
            try {
                $value = $body($scope);
            } catch (Throwable $error) {
                $this->fail($error);
            }

            $this->joining = true;

            while ($this->firstChild instanceof Strand) {
                $this->loop->park();
            }
        } finally {
            $this->joining = false;
            $this->closed = true;
            $owner->frame = $this->outer;
        }

        if ($this->failure instanceof Throwable) {
            throw $this->failure;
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
        $this->cancelled = true;

        for ($child = $this->firstChild; $child instanceof Strand; $child = $child->nextSibling) {
            $child->cancelled = true;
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

        if ($error instanceof Throwable && (!$child->cancelled || !$error instanceof Cancelled)) {
            $this->fail($error);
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

        try {
            $this->loop->logger?->warning('A scope dropped {class} while it unwound: {message}', [
                'class' => $error::class,
                'message' => $error->getMessage(),
                'exception' => $error,
            ]);
        } catch (Throwable) {
        }
    }
}
