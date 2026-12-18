<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Tests\Conformance;

use Cache\IntegrationTests\CachePoolTest;
use Override;
use Psr\Cache\CacheItemPoolInterface;
use PsrComponents\Cache\Tests\Fixtures\Filesystems;

final class FilesystemPoolConformanceTest extends CachePoolTest
{
    private static ?string $directory = null;

    #[Override]
    public function createCachePool(): CacheItemPoolInterface
    {
        self::$directory ??= Filesystems::fresh();

        return Filesystems::pool(directory: self::$directory);
    }
}
