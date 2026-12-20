<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache;

use DateInterval;
use Generator;
use Override;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Cache\InvalidArgumentException as PoolInvalidArgument;
use Psr\SimpleCache\CacheInterface;
use PsrComponents\Cache\Cache;
use PsrComponents\Cache\MemoryPool;
use PsrComponents\SimpleCache\Exceptions\InvalidKey;
use PsrComponents\SimpleCache\Exceptions\ValueNotSerializable;
use PsrComponents\SimpleCache\Internal\Failures;
use PsrComponents\SimpleCache\Internal\Keys;
use PsrComponents\SimpleCache\Internal\Ttl;
use PsrComponents\SimpleCache\Internal\Values;

final readonly class SimpleCache implements CacheInterface
{
    private ?Cache $ours;

    public function __construct(private CacheItemPoolInterface $pool = new MemoryPool())
    {
        $this->ours = $pool instanceof Cache ? $pool : null;
    }

    /**
     * @throws InvalidKey
     */
    #[Override]
    public function get(string $key, mixed $default = null): mixed
    {
        if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
            Keys::key($key);
        }

        try {
            if ($this->ours instanceof Cache) {
                return $this->ours->fetch($key, $default);
            }

            $item = $this->pool->getItem($key);

            return $item->isHit() ? $item->get() : $default;
        } catch (PoolInvalidArgument $failure) {
            throw Failures::from([$key], $failure);
        }
    }

    /**
     * @throws InvalidKey
     * @throws ValueNotSerializable
     */
    #[Override]
    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
            Keys::key($key);
        }

        try {
            if ($this->ours instanceof Cache && !$ttl instanceof DateInterval) {
                return $this->ours->put($key, $value, $ttl);
            }

            if (Ttl::past($ttl)) {
                return $this->pool->deleteItem($key);
            }

            if ($this->ours instanceof Cache) {
                return $this->ours->put($key, $value, $ttl);
            }

            return $this->pool->save($this->pool->getItem($key)->set($value)->expiresAfter($ttl));
        } catch (PoolInvalidArgument $failure) {
            throw Failures::from([$key], $failure);
        }
    }

    /**
     * @throws InvalidKey
     */
    #[Override]
    public function delete(string $key): bool
    {
        Keys::key($key);

        try {
            return $this->pool->deleteItem($key);
        } catch (PoolInvalidArgument $failure) {
            throw Failures::from([$key], $failure);
        }
    }

    #[Override]
    public function clear(): bool
    {
        return $this->pool->clear();
    }

    /**
     * @param iterable<mixed> $keys
     * @return iterable<string, mixed>
     * @throws InvalidKey
     */
    #[Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $keys = Keys::unique($keys);
        $found = [];

        if ($keys !== [] && $this->ours instanceof Cache) {
            try {
                return $this->ours->fetchMany($keys, $default);
            } catch (PoolInvalidArgument $failure) {
                throw Failures::from($keys, $failure);
            }
        }

        if ($keys !== []) {
            try {
                /** @var iterable<CacheItemInterface> $items */
                $items = $this->pool->getItems($keys);

                foreach ($items as $item) {
                    if ($item->isHit()) {
                        $found[$item->getKey()] = $item->get();
                    }
                }
            } catch (PoolInvalidArgument $failure) {
                throw Failures::from($keys, $failure);
            }
        }

        return (static function () use ($keys, $found, $default): Generator {
            foreach ($keys as $key) {
                yield $key => array_key_exists($key, $found) ? $found[$key] : $default;
            }
        })();
    }

    /**
     * @param iterable<mixed, mixed> $values
     * @throws InvalidKey
     * @throws ValueNotSerializable
     */
    #[Override]
    public function setMultiple(iterable $values, int|DateInterval|null $ttl = null): bool
    {
        $entries = Keys::entries($values);

        if ($entries === []) {
            return true;
        }

        $past = Ttl::past($ttl);
        $values = [];

        foreach ($entries as [$key, $value]) {
            if (!$past) {
                Values::check($key, $value);
            }

            $values[$key] = $value;
        }

        $keys = array_map(strval(...), array_keys($values));

        try {
            if ($past) {
                return $this->pool->deleteItems($keys);
            }

            $saved = true;

            if ($this->ours instanceof Cache) {
                foreach ($keys as $key) {
                    $saved = $this->ours->put($key, $values[$key], $ttl) && $saved;
                }

                return $saved;
            }

            $seen = [];
            /** @var iterable<CacheItemInterface> $items */
            $items = $this->pool->getItems($keys);

            foreach ($items as $item) {
                $seen[] = $item->getKey();
                $saved = $this->pool->saveDeferred($item->set($values[$item->getKey()])->expiresAfter($ttl)) && $saved;
            }

            foreach (array_diff($keys, $seen) as $key) {
                $saved = $this->pool->saveDeferred($this->pool->getItem($key)->set($values[$key])->expiresAfter($ttl)) && $saved;
            }

            return $this->pool->commit() && $saved;
        } catch (PoolInvalidArgument $failure) {
            throw Failures::from($keys, $failure);
        }
    }

    /**
     * @param iterable<mixed> $keys
     * @throws InvalidKey
     */
    #[Override]
    public function deleteMultiple(iterable $keys): bool
    {
        $keys = Keys::list($keys);

        if ($keys === []) {
            return true;
        }

        try {
            return $this->pool->deleteItems($keys);
        } catch (PoolInvalidArgument $failure) {
            throw Failures::from($keys, $failure);
        }
    }

    /**
     * @throws InvalidKey
     */
    #[Override]
    public function has(string $key): bool
    {
        Keys::key($key);

        try {
            return $this->pool->hasItem($key);
        } catch (PoolInvalidArgument $failure) {
            throw Failures::from([$key], $failure);
        }
    }
}
