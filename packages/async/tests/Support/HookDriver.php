<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use Override;
use PsrComponents\Async\Internal\Driver;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\SelectDriver;

final class HookDriver implements Driver
{
    /** @var ?Closure(): ?list<object> */
    public ?Closure $waiting = null;

    private readonly SelectDriver $inner;

    public function __construct()
    {
        $this->inner = new SelectDriver();
    }

    public function loop(): Loop
    {
        return new Loop(null, null, 100_000_000, $this);
    }

    #[Override]
    public function watch(mixed $stream, bool $write, object $waiter): void
    {
        $this->inner->watch($stream, $write, $waiter);
    }

    #[Override]
    public function unwatch(mixed $stream, bool $write, object $waiter): void
    {
        $this->inner->unwatch($stream, $write, $waiter);
    }

    #[Override]
    public function watching(): int
    {
        return $this->inner->watching();
    }

    #[Override]
    public function wait(?int $nanoseconds): array
    {
        $hook = $this->waiting;
        $this->waiting = null;

        if ($hook instanceof Closure && ($woken = $hook()) !== null) {
            return $woken;
        }

        return $this->inner->wait($nanoseconds);
    }
}
