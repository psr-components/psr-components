<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Tests\Support;

final class Seams
{
    public static int $fixed = 0;

    public static int $reset = 0;

    public static function fix(): void
    {
        ++self::$fixed;
    }

    public static function reset(): void
    {
        ++self::$reset;
    }
}
