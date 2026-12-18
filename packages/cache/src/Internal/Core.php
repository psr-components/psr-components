<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Cache\CacheItemInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Cache\CacheItem;
use PsrComponents\Cache\Events\CacheHit;
use PsrComponents\Cache\Events\CacheMiss;
use PsrComponents\Cache\Events\CacheWriteFailed;
use PsrComponents\Cache\Events\CacheWritten;
use PsrComponents\Cache\Events\TagsInvalidated;
use PsrComponents\Cache\Exceptions\InvalidBeta;
use PsrComponents\Cache\Exceptions\InvalidKey;
use PsrComponents\Cache\Exceptions\InvalidOption;
use Random\Randomizer;

/**
 * @internal
 */
final class Core
{
    private const string TAG = 'tag@';

    /** @var array<array-key, Entry> */
    private array $deferred = [];

    /**
     * @param (Closure(string, mixed, ?DateTimeImmutable, list<string>): void)|null $onSave
     */
    public function __construct(
        private readonly Store $store,
        private readonly string $namespace,
        private readonly ?int $defaultLifetime,
        float $lockTimeout,
        private readonly ClockInterface $clock,
        private readonly ?EventDispatcherInterface $dispatcher,
        private readonly Randomizer $randomizer,
        private readonly ?Closure $onSave = null,
    ) {
        try {
            Keys::namespace($namespace);
        } catch (InvalidKey $error) {
            throw new InvalidOption('namespace', sprintf('"%s" %s; use letters, digits, dots and dashes, such as "my-sdk"', addcslashes($namespace, "\0..\37\177"), $error->reason));
        }

        if ($defaultLifetime !== null && $defaultLifetime < 0) {
            throw new InvalidOption('defaultLifetime', sprintf('must be 0 or more seconds; got %d. Pass null for no expiry', $defaultLifetime));
        }

        if (!is_finite($lockTimeout) || $lockTimeout <= 0.0) {
            throw new InvalidOption('lockTimeout', sprintf('must be a finite number of seconds greater than 0; got %s. Pass a number of seconds, such as 10', is_nan($lockTimeout) ? 'NAN' : (string) $lockTimeout));
        }
    }

    public function __destruct()
    {
        $this->commit();
    }

    public function getItem(string $key): CacheItem
    {
        return $this->read([Keys::key($key)], true)[$key];
    }

    /**
     * @param array<array-key, string> $keys
     * @return iterable<string, CacheItem>
     */
    public function getItems(array $keys): iterable
    {
        $keys = self::keys($keys);
        $items = $keys === [] ? [] : $this->read($keys, true);

        return (static function () use ($keys, $items): iterable {
            foreach ($keys as $key) {
                yield $key => $items[$key];
            }
        })();
    }

    public function hasItem(string $key): bool
    {
        return $this->read([Keys::key($key)], false)[$key]->isHit();
    }

    public function clear(): bool
    {
        $this->deferred = [];

        if ($this->store->clear()) {
            return true;
        }

        $this->failed([], 'clear');

        return false;
    }

    public function deleteItem(string $key): bool
    {
        return $this->deleteItems([$key]);
    }

    /**
     * @param array<array-key, string> $keys
     */
    public function deleteItems(array $keys): bool
    {
        $keys = self::keys($keys);

        foreach ($keys as $key) {
            unset($this->deferred[$key]);
        }

        if ($keys === [] || $this->store->delete($keys)) {
            return true;
        }

        $this->failed($keys, 'delete');

        return false;
    }

    public function save(CacheItemInterface $item): bool
    {
        $key = $item->getKey();
        $entry = $this->entry($item);
        unset($this->deferred[$key]);

        if (!$entry instanceof Entry) {
            $this->failed([$key], 'save');

            return false;
        }

        return $this->persist([$key => $entry], 'save');
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        $key = $item->getKey();
        $entry = $this->entry($item);

        if (!$entry instanceof Entry) {
            unset($this->deferred[$key]);
            $this->failed([$key], 'save');

            return false;
        }

        $this->deferred[$key] = $entry;

        return true;
    }

    public function commit(): bool
    {
        if ($this->deferred === []) {
            return true;
        }

        $entries = $this->deferred;
        $this->deferred = [];

        return $this->persist($entries, 'commit');
    }

    /**
     * @param callable(CacheItem): mixed $compute
     * @throws InvalidBeta
     */
    public function get(string $key, callable $compute, float $beta = 1.0): mixed
    {
        if (is_nan($beta) || $beta < 0.0) {
            throw new InvalidBeta($beta);
        }

        $item = $this->read([Keys::key($key)], true)[$key];

        if ($item->isHit()) {
            return $item->get();
        }

        $value = $compute($item);
        $this->save($item->set($value));

        return $value;
    }

    public function invalidateTags(string ...$tags): bool
    {
        $tags = array_values($tags);

        foreach ($tags as $tag) {
            Keys::tag($tag);
        }

        $failed = false;

        foreach ($tags as $tag) {
            $key = self::TAG . $tag;
            $failed = ($this->store->increment($key) === null && isset($this->store->fetch([$key])[$key])) || $failed;
        }

        if ($failed) {
            $this->failed([], 'invalidateTags');

            return false;
        }

        $this->dispatcher?->dispatch(new TagsInvalidated($this->namespace, $tags));

        return true;
    }

    /**
     * @param array<array-key, string> $keys
     * @return list<string>
     */
    private static function keys(array $keys): array
    {
        $valid = [];

        foreach ($keys as $key) {
            $valid[] = Keys::key($key);
        }

        return $valid;
    }

    /**
     * @param list<string> $keys
     * @return array<array-key, CacheItem>
     */
    private function read(array $keys, bool $observe): array
    {
        $now = $this->clock->now();
        $timestamp = (float) $now->format('U.u');
        $entries = [];
        $fetch = [];

        foreach ($keys as $key) {
            if (isset($this->deferred[$key])) {
                $entries[$key] = $this->deferred[$key];
            } else {
                $fetch[] = $key;
            }
        }

        if ($fetch !== []) {
            foreach ($this->store->fetch($fetch) as $key => $value) {
                if ($value instanceof Entry) {
                    $entries[$key] = $value;
                }
            }
        }

        $counters = $this->counters($entries);
        $items = [];

        foreach ($keys as $key) {
            $entry = $entries[$key] ?? null;
            [$hit, $value] = $entry instanceof Entry && ($entry->expiresAt === null || $entry->expiresAt > $timestamp) && self::current($entry, $counters) ? Codec::unpack($entry) : [false, null];
            $items[$key] = $hit && $entry instanceof Entry
                ? Items::hit($key, $value, self::time($entry->expiresAt, $now->getTimezone()), array_map(strval(...), array_keys($entry->tags)), $this->clock, $this->defaultLifetime)
                : Items::miss($key, $this->clock, $this->defaultLifetime);

            if ($observe) {
                $this->dispatcher?->dispatch($hit ? new CacheHit($this->namespace, $key) : new CacheMiss($this->namespace, $key));
            }
        }

        return $items;
    }

    private function entry(CacheItemInterface $item): ?Entry
    {
        $key = Keys::key($item->getKey());
        [$payload, $serialized] = Codec::pack($key, $item->get());
        $expiration = $item instanceof CacheItem ? $item->expiration : Items::miss($key, $this->clock, $this->defaultLifetime)->expiration;
        $tags = $item instanceof CacheItem ? $item->tags : [];

        $this->onSave?->__invoke($key, $item->get(), $expiration, $tags);

        $versions = $this->versions($tags);

        return $versions === null ? null : new Entry($payload, $serialized, $expiration instanceof DateTimeImmutable ? (float) $expiration->format('U.u') : null, 0.0, $versions);
    }

    /**
     * @param list<string> $tags
     * @return array<array-key, int>|null
     */
    private function versions(array $tags): ?array
    {
        if ($tags === []) {
            return [];
        }

        $keys = array_map(static fn(string $tag): string => self::TAG . $tag, $tags);
        $found = $this->store->fetch($keys);
        $versions = [];

        foreach ($keys as $index => $key) {
            $version = $found[$key] ?? null;

            if (!is_int($version)) {
                $fresh = $this->randomizer->getInt(1, 2 ** 62);
                $version = $this->store->add($key, $fresh) ? $fresh : ($this->store->fetch([$key])[$key] ?? null);
            }

            if (!is_int($version)) {
                return null;
            }

            $versions[$tags[$index]] = $version;
        }

        return $versions;
    }

    /**
     * @param array<array-key, Entry> $entries
     * @return array<array-key, Entry|int>
     */
    private function counters(array $entries): array
    {
        $keys = [];

        foreach ($entries as $entry) {
            foreach (array_keys($entry->tags) as $tag) {
                $keys[self::TAG . $tag] = true;
            }
        }

        return $keys === [] ? [] : $this->store->fetch(array_map(strval(...), array_keys($keys)));
    }

    /**
     * @param array<array-key, Entry|int> $counters
     */
    private static function current(Entry $entry, array $counters): bool
    {
        return array_all($entry->tags, fn(int $version, $tag): bool => !(($counters[self::TAG . $tag] ?? null) !== $version));
    }

    /**
     * @param array<array-key, Entry> $entries
     */
    private function persist(array $entries, string $operation): bool
    {
        $now = (float) $this->clock->now()->format('U.u');
        $live = [];
        $dead = [];

        foreach ($entries as $key => $entry) {
            if ($entry->expiresAt !== null && $entry->expiresAt <= $now) {
                $dead[] = (string) $key;
            } else {
                $live[$key] = $entry;
            }
        }

        $stored = $live === [] || $this->store->store($live, $now);
        $deleted = $dead === [] || $this->store->delete($dead);

        if (!$stored || !$deleted) {
            $this->failed(array_map(strval(...), array_keys($entries)), $operation);

            return false;
        }

        foreach (array_keys($live) as $key) {
            $this->dispatcher?->dispatch(new CacheWritten($this->namespace, (string) $key));
        }

        return true;
    }

    /**
     * @param list<string> $keys
     */
    private function failed(array $keys, string $operation): void
    {
        $this->dispatcher?->dispatch(new CacheWriteFailed($this->namespace, $keys, $operation));
    }

    private static function time(?float $timestamp, DateTimeZone $timezone): ?DateTimeImmutable
    {
        if ($timestamp === null) {
            return null;
        }

        $time = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $timestamp));

        return $time === false ? null : $time->setTimezone($timezone);
    }
}
