<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

use Closure;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use PsrComponents\Cache\CacheItem;

/**
 * @internal
 */
final class Items
{
    /** @var (Closure(string, ClockInterface, ?int, mixed, bool, ?DateTimeImmutable, string...): CacheItem)|null */
    private static ?Closure $make = null;

    public static function miss(string $key, ClockInterface $clock, ?int $defaultLifetime = null): CacheItem
    {
        return self::make()($key, $clock, $defaultLifetime, null, false, null);
    }

    /**
     * @param list<string> $tags
     */
    public static function hit(string $key, mixed $value, ?DateTimeImmutable $expiration, array $tags, ClockInterface $clock, ?int $defaultLifetime = null): CacheItem
    {
        return self::make()($key, $clock, $defaultLifetime, $value, true, $expiration, ...$tags);
    }

    /**
     * @return Closure(string, ClockInterface, ?int, mixed, bool, ?DateTimeImmutable, string...): CacheItem
     */
    private static function make(): Closure
    {
        return self::$make ??= Closure::bind(static fn(string $key, ClockInterface $clock, ?int $defaultLifetime, mixed $value, bool $hit, ?DateTimeImmutable $expiration, string ...$tags): CacheItem => new CacheItem($key, $clock, $defaultLifetime, $value, $hit, $expiration, array_values($tags)), null, CacheItem::class);
    }
}
