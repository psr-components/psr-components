<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use Override;
use PsrComponents\Async\Internal\Driver;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Operations;
use PsrComponents\Async\Internal\StreamOperations;
use PsrComponents\Clock\Testing\FakeClock;

final class ProbeDriver implements Driver
{
    public int $watching = 0;

    public int $unwatched = 0;

    public ?Closure $unwatching = null;

    /** @var list<object> */
    public array $returns = [];

    /** @var list<?int> */
    public array $timeouts = [];

    private ?Operations $operations = null;

    public function loop(?FakeClock $clock = null): Loop
    {
        return new Loop($clock ?? new FakeClock('2026-01-01 00:00:00'), null, 100_000_000, $this);
    }

    #[Override]
    public function watch(mixed $stream, bool $write, object $waiter, bool $blocked = false): void {}

    #[Override]
    public function unwatch(mixed $stream, bool $write, object $waiter): void
    {
        ++$this->unwatched;

        if ($this->unwatching instanceof Closure) {
            ($this->unwatching)();
        }
    }

    #[Override]
    public function watching(): int
    {
        return $this->watching;
    }

    #[Override]
    public function readable(mixed $stream): ?bool
    {
        return false;
    }

    #[Override]
    public function flagged(mixed $stream): ?bool
    {
        return null;
    }

    #[Override]
    public function operations(): Operations
    {
        return $this->operations ??= new StreamOperations();
    }

    #[Override]
    public function wait(?int $nanoseconds): array
    {
        $this->timeouts[] = $nanoseconds;
        $returns = $this->returns;
        $this->returns = [];
        $this->watching = 0;

        return $returns;
    }
}
