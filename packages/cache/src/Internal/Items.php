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
    public static function miss(string $key, ClockInterface $clock, ?int $defaultLifetime = null): CacheItem
    {
        return self::factory($clock, $defaultLifetime)[0]($key);
    }

    /**
     * @return array{Closure(string): CacheItem, Closure(string, mixed, ?float, array<array-key, int>): CacheItem, Closure(CacheItem): (float|false|null), Closure(string, mixed): CacheItem}
     */
    public static function factory(ClockInterface $clock, ?int $defaultLifetime): array
    {
        return Closure::bind(static function () use ($clock, $defaultLifetime): array {
            $miss = new CacheItem($clock, $defaultLifetime, false);
            $hit = new CacheItem($clock, $defaultLifetime, true);

            return [
                static function (string $key) use ($miss): CacheItem {
                    $item = clone $miss;
                    $item->key = $key;

                    return $item;
                },
                static function (string $key, mixed $value, ?float $stamp, array $versions) use ($hit): CacheItem {
                    $item = clone $hit;
                    $item->key = $key;
                    $item->value = $value;
                    if ($stamp !== null) {
                        $item->stamp = $stamp;
                    }

                    if ($versions !== []) {
                        $item->tags = array_map(strval(...), array_keys($versions));
                    }

                    return $item;
                },
                static fn(CacheItem $item): float|false|null => $item->explicit ? $item->stamp ?? ($item->until instanceof DateTimeImmutable ? (float) $item->until->format('U.u') : null) : false,
                static function (string $key, mixed $value) use ($hit): CacheItem {
                    $item = clone $hit;
                    $item->key = $key;
                    $item->value = $value;

                    return $item;
                },
            ];
        }, null, CacheItem::class)();
    }
}
