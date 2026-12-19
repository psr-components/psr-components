<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Tests\Conformance;

use Override;
use Psr\Cache\CacheItemPoolInterface;
use PsrComponents\Cache\MemoryPool;
use PsrComponents\Clock\Testing\FakeClock;

final class MemoryConformanceTest extends ConformanceCase
{
    #[Override]
    protected function pool(FakeClock $clock): CacheItemPoolInterface
    {
        return new MemoryPool(clock: $clock);
    }
}
