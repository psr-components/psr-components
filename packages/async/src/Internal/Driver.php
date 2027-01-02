<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

/** @internal */
interface Driver
{
    public function watch(mixed $stream, bool $write, object $waiter, bool $blocked = false): void;

    /** @param resource|closed-resource $stream */
    public function unwatch(mixed $stream, bool $write, object $waiter): void;

    public function watching(): int;

    /** @param resource $stream */
    public function readable(mixed $stream): ?bool;

    /** @param resource $stream */
    public function flagged(mixed $stream): ?bool;

    /** @return list<object> */
    public function wait(?int $nanoseconds): array;

    public function operations(): Operations;
}
