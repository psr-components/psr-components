<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Tests\Conformance;

use Cache\IntegrationTests\TaggableCachePoolTest;
use Cache\TagInterop\TaggableCacheItemPoolInterface;
use Override;
use PsrComponents\Cache\Tests\Fixtures\Filesystems;

final class FilesystemTaggableConformanceTest extends TaggableCachePoolTest
{
    private static ?string $directory = null;

    #[Override]
    public function createCachePool(): TaggableCacheItemPoolInterface
    {
        self::$directory ??= Filesystems::fresh();

        return new TaggablePool(Filesystems::pool(directory: self::$directory));
    }
}
