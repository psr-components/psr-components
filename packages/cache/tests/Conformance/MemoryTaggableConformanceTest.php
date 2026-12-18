<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Tests\Conformance;

use Cache\IntegrationTests\TaggableCachePoolTest;
use Cache\TagInterop\TaggableCacheItemPoolInterface;
use Override;
use PsrComponents\Cache\MemoryPool;

final class MemoryTaggableConformanceTest extends TaggableCachePoolTest
{
    #[Override]
    public function createCachePool(): TaggableCacheItemPoolInterface
    {
        return new TaggablePool(new MemoryPool());
    }
}
