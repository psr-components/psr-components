<?php

declare(strict_types=1);

namespace PsrComponents\Async;

use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Strand;

final class Io
{
    /** @param resource $stream */
    public static function readable(mixed $stream): void
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            Loop::outside(static function () use ($stream): void {
                self::readable($stream);
            });

            return;
        }

        $strand->loop->ready($stream, false);
    }

    /** @param resource $stream */
    public static function writable(mixed $stream): void
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            Loop::outside(static function () use ($stream): void {
                self::writable($stream);
            });

            return;
        }

        $strand->loop->ready($stream, true);
    }
}
