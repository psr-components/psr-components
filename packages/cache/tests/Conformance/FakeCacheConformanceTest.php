<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Tests\Conformance;

use Cache\IntegrationTests\CachePoolTest;
use Override;
use Psr\Cache\CacheItemPoolInterface;
use PsrComponents\Cache\Testing\FakeCache;

final class FakeCacheConformanceTest extends CachePoolTest
{
    /** @var array<string, string> */
    protected array $skippedTests = [
        'testDeferredSaveWithoutCommit' => 'FakeCache keeps items in its own instance; a new instance starts empty.',
        'testSaveWithoutExpire' => 'FakeCache keeps items in its own instance; a new instance starts empty.',
    ];

    #[Override]
    public function createCachePool(): CacheItemPoolInterface
    {
        return new FakeCache();
    }
}
