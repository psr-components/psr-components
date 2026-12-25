<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Closure;
use Fiber;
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

    public mixed $result = null;

    public ?Throwable $error = null;

    public mixed $value = null;

    public ?Throwable $failure = null;

    public function __construct(public readonly Loop $loop, public readonly Closure $work) {}

    public function run(): void
    {
        $this->state = self::RUNNING;

        try {
            $this->result = ($this->work)();
        } catch (Throwable $error) {
            $this->error = $error;
        }

        $this->done = true;
    }
}
