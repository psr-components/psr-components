<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Tests\Conformance;

use Cache\IntegrationTests\CachePoolTest;
use Override;
use Psr\Cache\CacheItemPoolInterface;
use PsrComponents\Cache\MemoryPool;

final class MemoryPoolConformanceTest extends CachePoolTest
{
    protected array $skippedTests = [
        'testDeferredSaveWithoutCommit' => 'A memory pool lives only as long as its object.',
        'testSaveWithoutExpire' => 'A memory pool lives only as long as its object.',
    ];

    #[Override]
    public function createCachePool(): CacheItemPoolInterface
    {
        return new MemoryPool();
    }
}
