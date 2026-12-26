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

    /**
     * @psalm-var ?Fiber
     * @phpstan-var ?Fiber<mixed, mixed, mixed, mixed>
     */
    public ?Fiber $fiber = null;

    public int $state = self::READY;

    public bool $done = false;

    public bool $cancelled = false;

    public mixed $result = null;

    public ?Throwable $error = null;

    public mixed $value = null;

    public ?Throwable $failure = null;

    public ?Frame $frame = null;

    public ?Strand $previousSibling = null;

    public ?Strand $nextSibling = null;

    public ?Queue $awaiters = null;

    public function __construct(public readonly Loop $loop, public readonly Closure $work, public readonly ?Frame $home = null) {}

    public function run(): void
    {
        $this->state = self::RUNNING;

        if ($this->cancelled) {
            $this->error = new Cancelled();
        } else {
            try {
                $this->result = ($this->work)();
            } catch (Throwable $error) {
                if ($this->error instanceof Throwable) {
                    $this->loop->drop($error);
                } else {
                    $this->error = $error;
                }
            }
        }

        $this->end();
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
