<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

/** @internal */
final class Timers
{
    /** @var array<int, Waiter> */
    private array $heap = [];
    private int $size = 0;
    private int $counter = 0;

    public function set(Waiter $waiter, int $due, ?int $order = null): void
    {
        if ($waiter->slot >= 0) {
            $this->removeAt($waiter->slot);
        }

        $waiter->due = $due;
        $waiter->order = $order ?? $this->counter++;

        if ($this->size === 0) {
            $this->heap[0] = $waiter;
            $waiter->slot = 0;
            $this->size = 1;

            return;
        }

        $this->siftUp($this->size++, $waiter);
    }

    public function order(): int
    {
        return $this->counter++;
    }

    public function clear(Waiter $waiter): void
    {
        $slot = $waiter->slot;

        if ($slot < 0) {
            return;
        }

        if ($slot === $this->size - 1) {
            $waiter->slot = -1;
            unset($this->heap[--$this->size]);

            return;
        }

        $this->removeAt($slot);
    }

    public function holds(Waiter $waiter): bool
    {
        return $waiter->slot >= 0 && $waiter->slot < $this->size && $this->heap[$waiter->slot] === $waiter;
    }

    public function due(): ?int
    {
        return $this->size === 0 ? null : $this->heap[0]->due;
    }

    public function take(int $now): ?Waiter
    {
        if ($this->size === 0) {
            return null;
        }

        $top = $this->heap[0];

        if ($top->due > $now) {
            return null;
        }

        $this->removeAt(0);

        return $top;
    }

    public function count(): int
    {
        return $this->size;
    }

    private function removeAt(int $index): void
    {
        $removed = $this->heap[$index];
        $removed->slot = -1;
        $last = $this->heap[--$this->size];
        unset($this->heap[$this->size]);

        if ($index === $this->size) {
            return;
        }

        if ($this->siftUp($index, $last) === $index) {
            $this->siftDown($index, $last);
        }
    }

    private function siftUp(int $index, Waiter $waiter): int
    {
        $due = $waiter->due;
        $order = $waiter->order;

        while ($index > 0) {
            $parentIndex = ($index - 1) >> 1;
            $parent = $this->heap[$parentIndex];

            if ($parent->due < $due || ($parent->due === $due && $parent->order < $order)) {
                break;
            }

            $this->heap[$index] = $parent;
            $parent->slot = $index;
            $index = $parentIndex;
        }

        $this->heap[$index] = $waiter;
        $waiter->slot = $index;

        return $index;
    }

    private function siftDown(int $index, Waiter $waiter): void
    {
        $due = $waiter->due;
        $order = $waiter->order;
        $size = $this->size;

        while (($child = ($index << 1) + 1) < $size) {
            $candidate = $this->heap[$child];
            $right = $child + 1;

            if ($right < $size) {
                $other = $this->heap[$right];

                if ($other->due < $candidate->due || ($other->due === $candidate->due && $other->order < $candidate->order)) {
                    $child = $right;
                    $candidate = $other;
                }
            }

            if ($due < $candidate->due || ($due === $candidate->due && $order < $candidate->order)) {
                break;
            }

            $this->heap[$index] = $candidate;
            $candidate->slot = $index;
            $index = $child;
        }

        $this->heap[$index] = $waiter;
        $waiter->slot = $index;
    }
}
