<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\SimpleCache;

use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use Psr\SimpleCache\CacheInterface;
use PsrComponents\Cache\FilesystemPool;
use PsrComponents\Cache\MemoryPool;
use PsrComponents\SimpleCache\SimpleCache;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class SimpleCacheBench
{
    private const array VALUE = ['id' => 42, 'name' => 'Ada Lovelace', 'roles' => ['admin', 'editor']];

    private const array KEYS = ['k0', 'k1', 'k2', 'k3', 'k4', 'k5', 'k6', 'k7', 'k8', 'k9'];

    private const array VALUES = ['k0' => self::VALUE, 'k1' => self::VALUE, 'k2' => self::VALUE, 'k3' => self::VALUE, 'k4' => self::VALUE, 'k5' => self::VALUE, 'k6' => self::VALUE, 'k7' => self::VALUE, 'k8' => self::VALUE, 'k9' => self::VALUE];

    private CacheInterface $memory;

    private CacheInterface $filesystem;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'symfony' => ['name' => 'symfony'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $directory = sys_get_temp_dir() . '/psr-components-bench-simple-cache';

        [$this->memory, $this->filesystem] = match ($params['name']) {
            'psr-components' => [new SimpleCache(new MemoryPool()), new SimpleCache(new FilesystemPool(directory: $directory . '/psr-components'))],
            'symfony' => [new Psr16Cache(new ArrayAdapter()), new Psr16Cache(new FilesystemAdapter('bench', 0, $directory . '/symfony'))],
            default => throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\"."),
        };

        $this->memory->set('hit', self::VALUE);
        $this->memory->set('ttl', self::VALUE, 3600);
        $this->filesystem->set('hit', self::VALUE);

        foreach (self::KEYS as $key) {
            $this->memory->set($key, self::VALUE);
        }
    }

    public function benchGetHit(): void
    {
        $this->memory->get('hit');
    }

    public function benchGetHitTtl(): void
    {
        $this->memory->get('ttl');
    }

    public function benchGetMiss(): void
    {
        $this->memory->get('miss');
    }

    public function benchSet(): void
    {
        $this->memory->set('set', self::VALUE);
    }

    public function benchSetTtl(): void
    {
        $this->memory->set('set', self::VALUE, 3600);
    }

    public function benchGetMultiple(): void
    {
        iterator_count($this->memory->getMultiple(self::KEYS));
    }

    public function benchSetMultiple(): void
    {
        $this->memory->setMultiple(self::VALUES);
    }

    public function benchFilesystemGetHit(): void
    {
        $this->filesystem->get('hit');
    }
}
