<?php

declare(strict_types=1);

namespace PsrComponents\Async;

use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Options;
use PsrComponents\Async\Internal\Queue;
use PsrComponents\Async\Internal\Strand;

final class Io
{
    /** @param resource $stream */
    public static function readable(mixed $stream, float|int|null $timeout = null, ?Condition $or = null): bool
    {
        return self::wait($stream, false, $timeout === null ? null : Options::nanoseconds('timeout', $timeout), $or?->waiters);
    }

    /** @param resource $stream */
    public static function writable(mixed $stream, float|int|null $timeout = null, ?Condition $or = null): bool
    {
        return self::wait($stream, true, $timeout === null ? null : Options::nanoseconds('timeout', $timeout), $or?->waiters);
    }

    /** @param resource $stream */
    private static function wait(mixed $stream, bool $write, ?int $nanoseconds, ?Queue $or): bool
    {
        $strand = Loop::strand();

        if ($strand instanceof Strand) {
            return $strand->loop->ready($stream, $write, $nanoseconds, $or);
        }

        return Loop::outside(static fn(): bool => self::wait($stream, $write, $nanoseconds, $or));
    }
}
