<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Tests\Conformance;

use Cache\IntegrationTests\CachePoolTest;
use Override;
use Psr\Cache\CacheItemPoolInterface;
use PsrComponents\Cache\Tests\Fixtures\ApcuPools;

final class ApcuPoolConformanceTest extends CachePoolTest
{
    #[Override]
    public function createCachePool(): CacheItemPoolInterface
    {
        return ApcuPools::make('conformance');
    }
}
