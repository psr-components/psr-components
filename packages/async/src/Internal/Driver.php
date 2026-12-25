<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

/** @internal */
interface Driver
{
    /** @param resource $stream */
    public function watch(mixed $stream, bool $write, object $waiter): void;

    /** @param resource|closed-resource $stream */
    public function unwatch(mixed $stream, bool $write, object $waiter): void;

    public function watching(): int;

    /** @return list<object> */
    public function wait(?int $nanoseconds): array;
}
