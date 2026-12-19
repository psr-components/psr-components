<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

use Fiber;

/**
 * @internal
 */
final class InFlight
{
    /** @var array<string, list<int>> */
    private static array $computing = [];

    public static function begin(string $key): void
    {
        self::$computing[$key][] = self::caller();
    }

    public static function end(string $key): void
    {
        $owners = self::$computing[$key] ?? [];
        array_splice($owners, (int) array_search(self::caller(), $owners, true), 1);

        if ($owners === []) {
            unset(self::$computing[$key]);
        } else {
            self::$computing[$key] = $owners;
        }
    }

    public static function busy(string $key): bool
    {
        return isset(self::$computing[$key]);
    }

    public static function waitable(string $key): bool
    {
        $fiber = Fiber::getCurrent();

        return $fiber instanceof Fiber && !in_array(spl_object_id($fiber), self::$computing[$key] ?? [], true);
    }

    private static function caller(): int
    {
        $fiber = Fiber::getCurrent();

        return $fiber instanceof Fiber ? spl_object_id($fiber) : 0;
    }
}
