<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Tests\Conformance;

use Cache\IntegrationTests\SimpleCacheTest;
use Override;
use Psr\Cache\CacheItemPoolInterface;
use Psr\SimpleCache\CacheInterface;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\SimpleCache\SimpleCache;

abstract class ConformanceCase extends SimpleCacheTest
{
    private ?FakeClock $clock = null;

    abstract protected function pool(FakeClock $clock): CacheItemPoolInterface;

    #[Override]
    public function createSimpleCache(): CacheInterface
    {
        return new SimpleCache($this->pool($this->clock()));
    }

    #[Override]
    public function advanceTime($seconds): void
    {
        $this->clock()->advance($seconds);
    }

    protected function clock(): FakeClock
    {
        return $this->clock ??= new FakeClock();
    }
}
