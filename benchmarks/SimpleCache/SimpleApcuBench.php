<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\SimpleCache;

use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use Psr\SimpleCache\CacheInterface;
use PsrComponents\Cache\ApcuPool;
use PsrComponents\SimpleCache\SimpleCache;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Psr16Cache;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class SimpleApcuBench
{
    private CacheInterface $cache;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        if (!extension_loaded('apcu') || !apcu_enabled()) {
            return;
        }

        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'symfony' => ['name' => 'symfony'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $this->cache = match ($params['name']) {
            'psr-components' => new SimpleCache(new ApcuPool(namespace: 'bench-simple')),
            'symfony' => new Psr16Cache(new ApcuAdapter('bench-simple')),
            default => throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\"."),
        };

        $this->cache->set('hit', ['id' => 42, 'name' => 'Ada Lovelace', 'roles' => ['admin', 'editor']]);
    }

    public function benchApcuGetHit(): void
    {
        $this->cache->get('hit');
    }
}
