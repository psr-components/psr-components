<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Closure;
use Fiber;
use PsrComponents\Async\Exceptions\Cancelled;
use Throwable;

/** @internal */
final class Strand extends Waiter
{
    public const int RUNNING = 0;
    public const int WAITING = 1;
    public const int READY = 2;
    public const int PASSING = 3;

    /**
     * @psalm-var ?Fiber
     * @phpstan-var ?Fiber<mixed, mixed, mixed, mixed>
     */
    public ?Fiber $fiber = null;

    public int $state = self::READY;

    public bool $done = false;

    public bool $cancelled = false;

    public bool $halted = false;

    public mixed $result = null;

    public ?Throwable $error = null;

    public mixed $value = null;

    public ?Throwable $failure = null;

    public ?Frame $frame = null;

    public ?self $previousSibling = null;

    public ?self $nextSibling = null;

    public ?Queue $awaiters = null;

    /** @var resource|closed-resource|null */
    public mixed $stream = null;

    public bool $writing = false;

    public int $deadlines = 0;

    public int $polled = 0;

    public function __construct(public readonly Loop $loop, public readonly Closure $work, public readonly ?Frame $home = null) {}

    public function run(): void
    {
        $this->state = self::RUNNING;

        try {
            if ($this->cancelled) {
                throw new Cancelled();
            }

            $this->result = ($this->work)();
        } catch (Throwable $error) {
            if (!$this->error instanceof Throwable) {
                $this->error = $error;
            } elseif (!$error instanceof Cancelled || !$this->cancelled) {
                $this->loop->drop($error);
            }
        }

        $this->end();
    }

    public function cancel(): void
    {
        if (!$this->done && !$this->halted) {
            $this->halted = true;
            $this->cancelFrames(null);
        }
    }

    public function cancelFrames(?Frame $entry): void
    {
        $start = $this->frame;

        for ($frame = $start; $frame instanceof Frame && $frame !== $entry; $frame = $frame->outer) {
            if ($frame->shield) {
                $start = $frame->outer;
            }
        }

        for ($frame = $start; $frame instanceof Frame && $frame !== $entry; $frame = $frame->outer) {
            if (!$frame->cancelled) {
                $frame->cancelled = true;
                $frame->cancelChildren();
            }
        }

        if ($start === $this->frame) {
            $this->cancelled = true;

            if ($this->frame?->joining !== true) {
                $this->loop->interrupt($this);
            }
        }
    }

    public function end(): void
    {
        if ($this->done) {
            return;
        }

        $this->finish();
        $this->home?->leave($this);
    }

    public function finish(): void
    {
        $this->done = true;
        $awaiters = $this->awaiters;

        if ($awaiters instanceof Queue) {
            while (($awaiter = $awaiters->shift()) instanceof self) {
                $awaiter->loop->wake($awaiter);
            }
        }
    }
}
