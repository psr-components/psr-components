<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

/** @internal */
final class Queue
{
    private ?Waiter $head = null;
    private ?Waiter $tail = null;

    public function push(Waiter $waiter): void
    {
        $waiter->queue = $this;
        $waiter->after = null;
        $tail = $this->tail;
        $waiter->before = $tail;

        if (!$tail instanceof \PsrComponents\Async\Internal\Waiter) {
            $this->head = $waiter;
        } else {
            $tail->after = $waiter;
        }

        $this->tail = $waiter;
    }

    public function shift(): ?Waiter
    {
        $head = $this->head;

        if (!$head instanceof \PsrComponents\Async\Internal\Waiter) {
            return null;
        }

        $next = $head->after;
        $this->head = $next;

        if (!$next instanceof \PsrComponents\Async\Internal\Waiter) {
            $this->tail = null;
        } else {
            $next->before = null;
        }

        $head->queue = null;
        $head->after = null;

        return $head;
    }

    public function first(): ?Waiter
    {
        return $this->head;
    }

    public function remove(Waiter $waiter): void
    {
        if ($waiter->queue !== $this) {
            return;
        }

        $before = $waiter->before;
        $after = $waiter->after;

        if (!$before instanceof \PsrComponents\Async\Internal\Waiter) {
            $this->head = $after;
        } else {
            $before->after = $after;
        }

        if (!$after instanceof \PsrComponents\Async\Internal\Waiter) {
            $this->tail = $before;
        } else {
            $after->before = $before;
        }

        $waiter->queue = null;
        $waiter->before = null;
        $waiter->after = null;
    }

    public function isEmpty(): bool
    {
        return !$this->head instanceof \PsrComponents\Async\Internal\Waiter;
    }
}
