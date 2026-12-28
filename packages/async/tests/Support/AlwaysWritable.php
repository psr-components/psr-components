<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use Override;
use PsrComponents\Async\Backend;
use PsrComponents\Async\Internal\Driver;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Operations;
use PsrComponents\Async\Internal\PollDriver;
use PsrComponents\Async\Internal\SelectDriver;

final class AlwaysWritable implements Driver
{
    public static int $asked = 0;

    /** @var list<object> */
    private array $writers = [];

    public function __construct(private readonly Driver $inner)
    {
        self::$asked = 0;
    }

    /** @return array<string, array{Closure(Closure): mixed}> */
    public static function runners(): array
    {
        return [
            'always writable select' => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, new self(new SelectDriver()), Backend::Select)->run($main)],
            'always writable poll' => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, new self(new PollDriver()), Backend::Poll)->run($main)],
        ];
    }

    #[Override]
    public function watch(mixed $stream, bool $write, object $waiter): void
    {
        if ($write) {
            ++self::$asked;
            $this->writers[] = $waiter;

            return;
        }

        $this->inner->watch($stream, $write, $waiter);
    }

    #[Override]
    public function unwatch(mixed $stream, bool $write, object $waiter): void
    {
        if ($write) {
            $this->writers = array_values(array_filter($this->writers, static fn(object $writer): bool => $writer !== $waiter));

            return;
        }

        $this->inner->unwatch($stream, $write, $waiter);
    }

    #[Override]
    public function watching(): int
    {
        return $this->inner->watching() + \count($this->writers);
    }

    #[Override]
    public function wait(?int $nanoseconds): array
    {
        if ($this->writers === []) {
            return $this->inner->wait($nanoseconds);
        }

        $writers = $this->writers;
        $this->writers = [];

        return [...$writers, ...$this->inner->wait(0)];
    }

    #[Override]
    public function operations(): Operations
    {
        return $this->inner->operations();
    }
}
