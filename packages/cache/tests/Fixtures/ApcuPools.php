<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Tests\Fixtures;

use PHPUnit\Framework\SkippedWithMessageException;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Cache\ApcuPool;
use PsrComponents\Cache\Exceptions\ApcuUnavailable;
use PsrComponents\Clock\SystemClock;

final class ApcuPools
{
    public static function make(?string $namespace = null, ?ClockInterface $clock = null, ?EventDispatcherInterface $dispatcher = null, ?int $defaultLifetime = null, float $lockTimeout = 10.0): ApcuPool
    {
        try {
            $pool = new ApcuPool(namespace: $namespace ?? '', defaultLifetime: $defaultLifetime, lockTimeout: $lockTimeout, clock: $clock ?? new SystemClock(), dispatcher: $dispatcher);
        } catch (ApcuUnavailable $unavailable) {
            throw new SkippedWithMessageException($unavailable->getMessage());
        }

        if ($namespace === null) {
            $pool->clear();
        }

        return $pool;
    }
}
