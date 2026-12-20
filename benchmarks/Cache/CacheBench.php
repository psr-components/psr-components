<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Cache;

use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use Psr\Cache\CacheItemPoolInterface;
use PsrComponents\Cache\FilesystemPool;
use PsrComponents\Cache\MemoryPool;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Contracts\Cache\ItemInterface;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class CacheBench
{
    private const array VALUE = ['id' => 42, 'name' => 'Ada Lovelace', 'roles' => ['admin', 'editor']];

    private string $name = '';

    private CacheItemPoolInterface $memory;

    private CacheItemPoolInterface $filesystem;

    private CacheItemPoolInterface $tagged;

    private int $misses = 0;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'symfony' => ['name' => 'symfony'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $this->name = $params['name'];
        $directory = sys_get_temp_dir() . '/psr-components-bench-cache';

        [$this->memory, $this->filesystem, $this->tagged] = match ($this->name) {
            'psr-components' => [new MemoryPool(), new FilesystemPool(directory: $directory . '/psr-components'), new MemoryPool()],
            'symfony' => [new ArrayAdapter(), new FilesystemAdapter('bench', 0, $directory . '/symfony'), new TagAwareAdapter(new ArrayAdapter())],
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };

        $this->memory->save($this->memory->getItem('hit')->set(self::VALUE));
        $this->memory->save($this->memory->getItem('ttl')->set(self::VALUE)->expiresAfter(3600));
        $this->filesystem->save($this->filesystem->getItem('hit')->set(self::VALUE));
        $item = $this->tagged->getItem('hit')->set(self::VALUE);
        $this->tagged->save($this->name === 'psr-components' && $item instanceof \PsrComponents\Cache\CacheItem ? $item->tag('users') : ($item instanceof ItemInterface ? $item->tag('users') : $item));
    }

    public function benchMemoryHit(): void
    {
        $this->memory->getItem('hit')->get();
    }

    public function benchMemoryMissAndSave(): void
    {
        $item = $this->memory->getItem('miss.' . ++$this->misses);
        $this->memory->save($item->set(self::VALUE));
    }

    public function benchMemoryHitTtl(): void
    {
        $this->memory->getItem('ttl')->get();
    }

    public function benchMemoryMissAndSaveTtl(): void
    {
        $item = $this->memory->getItem('miss.ttl.' . ++$this->misses);
        $this->memory->save($item->set(self::VALUE)->expiresAfter(3600));
    }

    public function benchFilesystemHit(): void
    {
        $this->filesystem->getItem('hit')->get();
    }

    public function benchTaggedHit(): void
    {
        $this->tagged->getItem('hit')->get();
    }

    public function benchGetHit(): void
    {
        $this->get('hit');
    }

    public function benchGetHitTtl(): void
    {
        $this->get('ttl');
    }

    private function get(string $key): void
    {
        $compute = static fn(): array => self::VALUE;

        if ($this->memory instanceof MemoryPool) {
            $this->memory->get($key, $compute);
        } elseif ($this->memory instanceof ArrayAdapter) {
            $this->memory->get($key, $compute);
        }
    }
}
