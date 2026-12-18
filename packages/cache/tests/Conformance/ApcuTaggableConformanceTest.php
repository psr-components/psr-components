<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Tests\Conformance;

use Cache\IntegrationTests\TaggableCachePoolTest;
use Cache\TagInterop\TaggableCacheItemPoolInterface;
use Override;
use PsrComponents\Cache\Tests\Fixtures\ApcuPools;

final class ApcuTaggableConformanceTest extends TaggableCachePoolTest
{
    #[Override]
    public function createCachePool(): TaggableCacheItemPoolInterface
    {
        return new TaggablePool(ApcuPools::make('conformance'));
    }
}
