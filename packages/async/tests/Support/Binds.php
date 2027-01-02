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
use PsrComponents\Async\Internal\StreamOperations;

final class Binds implements Driver
{
    private readonly StreamOperations $operations;

    public function __construct(private readonly Driver $inner, bool $exclusive)
    {
        $this->operations = new StreamOperations(exclusive: $exclusive);
    }

    /** @return array<string, array{Closure(Closure): mixed}> */
    public static function runners(): array
    {
        return array_map(static fn(array $row): array => [$row[0]], self::rows());
    }

    /** @return array<string, array{Closure(Closure): mixed, bool}> */
    public static function exclusive(): array
    {
        return self::rows();
    }

    /** @return array<string, array{Closure(Closure): mixed, bool}> */
    private static function rows(): array
    {
        $streams = PHP_VERSION_ID >= 80_600;
        $sockets = $streams || \extension_loaded('sockets');

        return [
            'select, bound by a stream' => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, new self(new SelectDriver(), false), Backend::Select)->run($main), $streams],
            'poll, bound by a stream' => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, new self(new PollDriver(), false), Backend::Poll)->run($main), $streams],
            'select, bound by ext-sockets' => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, new self(new SelectDriver(), true), Backend::Select)->run($main), $sockets],
            'poll, bound by ext-sockets' => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, new self(new PollDriver(), true), Backend::Poll)->run($main), $sockets],
        ];
    }

    #[Override]
    public function watch(mixed $stream, bool $write, object $waiter, bool $blocked = false): void
    {
        $this->inner->watch($stream, $write, $waiter, $blocked);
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
    public function readable(mixed $stream): ?bool
    {
        return $this->inner->readable($stream);
    }

    #[Override]
    public function flagged(mixed $stream): ?bool
    {
        return $this->inner->flagged($stream);
    }

    #[Override]
    public function wait(?int $nanoseconds): array
    {
        return $this->inner->wait($nanoseconds);
    }

    #[Override]
    public function operations(): Operations
    {
        return $this->operations;
    }
}
