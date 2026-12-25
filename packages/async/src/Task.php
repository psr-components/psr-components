<?php

declare(strict_types=1);

namespace PsrComponents\Async;

use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Strand;

final class Task
{
    public static function sleep(float|int $seconds): void
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            Loop::outside(static function () use ($seconds): void {
                self::sleep($seconds);
            });

            return;
        }

        $strand->loop->sleep($seconds);
    }

    public static function pass(): void
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            Loop::outside(static function (): void {
                self::pass();
            });

            return;
        }

        $strand->loop->pass();
    }
}
