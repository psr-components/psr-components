<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

/**
 * @internal
 */
final class InFlight
{
    /** @var array<string, int> */
    private static array $computing = [];

    public static function begin(string $key): void
    {
        self::$computing[$key] = (self::$computing[$key] ?? 0) + 1;
    }

    public static function end(string $key): void
    {
        if (--self::$computing[$key] < 1) {
            unset(self::$computing[$key]);
        }
    }

    public static function busy(string $key): bool
    {
        return isset(self::$computing[$key]);
    }
}
