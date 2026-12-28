<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

/** @internal */
final class Extensions
{
    /** @var list<string> */
    public static array $hidden = [];

    public static function missing(string $extension): bool
    {
        return !extension_loaded($extension) || in_array($extension, self::$hidden, true);
    }
}
