<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Tests\Conformance;

use Cache\IntegrationTests\SimpleCacheTest;
use Override;
use Psr\SimpleCache\CacheInterface;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\SimpleCache\Testing\FakeSimpleCache;

final class FakeConformanceTest extends SimpleCacheTest
{
    private ?FakeClock $clock = null;

    #[Override]
    public function createSimpleCache(): CacheInterface
    {
        return new FakeSimpleCache($this->clock ??= new FakeClock());
    }

    #[Override]
    public function advanceTime($seconds): void
    {
        ($this->clock ??= new FakeClock())->advance($seconds);
    }
}
