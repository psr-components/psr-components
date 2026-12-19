<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Tests\Fixtures;

use Closure;
use PsrComponents\Cache\MemoryPool;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\SimpleCache\SimpleCache;

final class Caches
{
    /**
     * @return array<string, array{Closure(FakeClock, ?int=): array{SimpleCache, RecordingCache|ForeignPool}}>
     */
    public static function all(): array
    {
        return [
            'ours' => [self::ours(...)],
            'foreign' => [self::foreign(...)],
        ];
    }

    /**
     * @return array{SimpleCache, RecordingCache}
     */
    public static function ours(FakeClock $clock, ?int $defaultLifetime = null): array
    {
        $pool = new RecordingCache(new MemoryPool(defaultLifetime: $defaultLifetime, clock: $clock));

        return [new SimpleCache($pool), $pool];
    }

    /**
     * @return array{SimpleCache, ForeignPool}
     */
    public static function foreign(FakeClock $clock, ?int $defaultLifetime = null): array
    {
        $pool = new ForeignPool($clock, $defaultLifetime);

        return [new SimpleCache($pool), $pool];
    }

    public static function clock(): FakeClock
    {
        return new FakeClock('2026-12-19T00:00:00+00:00');
    }
}
