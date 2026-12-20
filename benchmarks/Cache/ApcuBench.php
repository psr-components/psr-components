<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Cache;

use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use Psr\Cache\CacheItemPoolInterface;
use PsrComponents\Cache\ApcuPool;
use Symfony\Component\Cache\Adapter\ApcuAdapter;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class ApcuBench
{
    private const array VALUE = ['id' => 42, 'name' => 'Ada Lovelace', 'roles' => ['admin', 'editor']];

    private CacheItemPoolInterface $pool;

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
        $this->pool = match ($params['name']) {
            'psr-components' => new ApcuPool(namespace: 'bench'),
            'symfony' => new ApcuAdapter('bench'),
            default => throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\"."),
        };

        $this->pool->save($this->pool->getItem('hit')->set(self::VALUE));
        $this->pool->save($this->pool->getItem('ttl')->set(self::VALUE)->expiresAfter(3600));
    }

    public function benchApcuHit(): void
    {
        $this->pool->getItem('hit')->get();
    }

    public function benchApcuHitTtl(): void
    {
        $this->pool->getItem('ttl')->get();
    }
}
