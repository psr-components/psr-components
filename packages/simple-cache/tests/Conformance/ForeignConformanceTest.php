<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Tests\Conformance;

use Override;
use Psr\Cache\CacheItemPoolInterface;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\SimpleCache\Tests\Fixtures\ForeignPool;

final class ForeignConformanceTest extends ConformanceCase
{
    #[Override]
    protected function pool(FakeClock $clock): CacheItemPoolInterface
    {
        return new ForeignPool($clock);
    }
}
