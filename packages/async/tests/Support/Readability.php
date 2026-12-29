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

final class Readability implements Driver
{
    public static int $asked = 0;

    private ?object $early = null;

    public function __construct(private readonly Driver $inner, private bool $once)
    {
        self::$asked = 0;
    }

    /** @return array<string, array{Closure(Closure): mixed}> */
    public static function asTheSystemSays(): array
    {
        return self::runners(false, 'as the system says');
    }

    /** @return array<string, array{Closure(Closure): mixed}> */
    public static function onceBeforeAnythingIsThere(): array
    {
        return self::runners(true, 'readable once before anything is there');
    }

    /** @return array<string, array{Closure(Closure): mixed}> */
    private static function runners(bool $once, string $name): array
    {
        return [
            "{$name} select" => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, new self(new SelectDriver(), $once), Backend::Select)->run($main)],
            "{$name} poll" => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, new self(new PollDriver(), $once), Backend::Poll)->run($main)],
        ];
    }

    #[Override]
    public function watch(mixed $stream, bool $write, object $waiter, bool $blocked = false): void
    {
        if (!$write) {
            ++self::$asked;

            if ($this->once) {
                $this->once = false;
                $this->early = $waiter;

                return;
            }
        }

        $this->inner->watch($stream, $write, $waiter, $blocked);
    }

    #[Override]
    public function unwatch(mixed $stream, bool $write, object $waiter): void
    {
        if ($this->early === $waiter) {
            $this->early = null;

            return;
        }

        $this->inner->unwatch($stream, $write, $waiter);
    }

    #[Override]
    public function watching(): int
    {
        return $this->inner->watching() + ($this->early === null ? 0 : 1);
    }

    #[Override]
    public function wait(?int $nanoseconds): array
    {
        $early = $this->early;

        if ($early === null) {
            return $this->inner->wait($nanoseconds);
        }

        $this->early = null;

        return [$early, ...$this->inner->wait(0)];
    }

    #[Override]
    public function operations(): Operations
    {
        return $this->inner->operations();
    }
}
