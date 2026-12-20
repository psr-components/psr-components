<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

use Closure;
use DateInterval;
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
use PsrComponents\Cache\Events\Operation;
use PsrComponents\Cache\Events\TagsInvalidated;
use PsrComponents\Cache\Events\ValueComputed;
use PsrComponents\Cache\Exceptions\InvalidBeta;
use PsrComponents\Cache\Exceptions\InvalidKey;
use PsrComponents\Cache\Exceptions\InvalidOption;
use PsrComponents\Clock\Waiting;
use Random\IntervalBoundary;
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
     * @param (Closure(list<string>): void)|null $onInvalidate
     */
    public function __construct(
        private readonly Store $store,
        private readonly string $namespace,
        private readonly ?int $defaultLifetime,
        private readonly float $lockTimeout,
        private readonly ClockInterface $clock,
        private readonly ?EventDispatcherInterface $dispatcher,
        private readonly Randomizer $randomizer,
        private readonly ?Closure $onSave = null,
        private readonly ?Closure $onInvalidate = null,
    ) {
        try {
            Keys::namespace($namespace);
        } catch (InvalidKey $error) {
            throw new InvalidOption('namespace', sprintf('"%s" %s; use letters, digits, dots and dashes, such as "my-sdk"', addcslashes($namespace, "\0..\37\177"), $error->reason));
        }

        if ($defaultLifetime !== null && $defaultLifetime < 1) {
            throw new InvalidOption('defaultLifetime', sprintf('must be 1 or more seconds; got %d. Pass null for no expiry', $defaultLifetime));
        }

        if (!is_finite($lockTimeout) || $lockTimeout <= 0.0) {
            throw new InvalidOption('lockTimeout', sprintf('must be a finite number of seconds greater than 0; got %s. Pass a number of seconds, such as 10', is_nan($lockTimeout) ? 'NAN' : (string) $lockTimeout));
        }
    }

    public function __destruct()
    {
        $this->commit();
    }

    public function fetch(string $key, mixed $default = null): mixed
    {
        $key = Keys::key($key);
        $hit = $this->one($key);
        $this->observe($key, $hit !== null);

        return $hit === null ? $default : $hit[1];
    }

    /**
     * @param array<array-key, string> $keys
     * @return iterable<string, mixed>
     */
    public function fetchMany(array $keys, mixed $default = null): iterable
    {
        $keys = self::keys($keys);
        $hits = $keys === [] ? [] : $this->load($keys);

        foreach ($keys as $key) {
            $this->observe($key, isset($hits[$key]));
        }

        return (static function () use ($keys, $hits, $default): iterable {
            foreach ($keys as $key) {
                yield $key => isset($hits[$key]) ? $hits[$key][1] : $default;
            }
        })();
    }

    public function put(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        $key = Keys::key($key);

        if ($ttl === null) {
            return $this->write(Items::miss($key, $this->clock, $this->defaultLifetime)->set($value), 0.0);
        }

        $now = DateTimeImmutable::createFromInterface($this->clock->now());
        $until = $ttl instanceof DateInterval ? $now->add($ttl) : $now->modify("+{$ttl} seconds");

        if ($until <= $now) {
            return $this->deleteItems([$key]);
        }

        return $this->write(Items::miss($key, $this->clock, $this->defaultLifetime)->set($value)->expiresAt($until), 0.0);
    }

    public function getItem(string $key): CacheItem
    {
        $key = Keys::key($key);
        $hit = $this->one($key);
        $this->observe($key, $hit !== null);

        return $hit === null ? Items::miss($key, $this->clock, $this->defaultLifetime) : $this->item($key, $hit[0], $hit[1]);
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
        return $this->one(Keys::key($key)) !== null;
    }

    public function clear(): bool
    {
        $this->deferred = [];

        if ($this->store->clear()) {
            return true;
        }

        $this->failed([], Operation::Clear);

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

        $this->failed($keys, Operation::Delete);

        return false;
    }

    public function save(CacheItemInterface $item): bool
    {
        return $this->write($item, 0.0);
    }

    private function write(CacheItemInterface $item, float $delta): bool
    {
        $key = $item->getKey();
        $entry = $this->entry($item, $delta);
        unset($this->deferred[$key]);

        if (!$entry instanceof Entry) {
            $this->failed([$key], Operation::Save);

            return false;
        }

        return $this->persist([$key => $entry], Operation::Save);
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        $key = $item->getKey();
        $entry = $this->entry($item, 0.0);

        if (!$entry instanceof Entry) {
            unset($this->deferred[$key]);
            $this->failed([$key], Operation::Save);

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

        return $this->persist($entries, Operation::Commit);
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

        $key = Keys::key($key);
        $hit = $this->one($key);
        $this->observe($key, $hit !== null);

        if ($hit !== null) {
            if (!$this->early($hit[0], $beta) || InFlight::busy($this->flight($key)) || !$this->store->lock($key)) {
                return $hit[1];
            }

            return $this->compute($key, $compute, true, true);
        }

        $deadline = null;
        $flight = $this->flight($key);

        while (true) {
            $busy = InFlight::busy($flight);

            if ($busy && !InFlight::waitable($flight)) {
                return $this->compute($key, $compute, false, false);
            }

            if (!$busy && $this->store->lock($key)) {
                $hit = $this->one($key);

                if ($hit !== null) {
                    $this->store->unlock($key);

                    return $hit[1];
                }

                return $this->compute($key, $compute, true, false);
            }

            $deadline ??= $this->clock->now()->modify(sprintf('+%d microseconds', (int) round($this->lockTimeout * 1_000_000.0)));

            if ($this->clock->now() >= $deadline || !Waiting::wait($this->clock, 0.01)) {
                return $this->compute($key, $compute, false, false);
            }

            $hit = $this->one($key);

            if ($hit !== null) {
                return $hit[1];
            }
        }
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
            $failed = !$this->bump($key) || $failed;
        }

        if ($failed) {
            $this->failed([], Operation::InvalidateTags);

            return false;
        }

        $this->onInvalidate?->__invoke($tags);
        $this->dispatcher?->dispatch(new TagsInvalidated($this->namespace, $tags));

        return true;
    }

    private function bump(string $key): bool
    {
        return array_any([1, 2], fn(int $ignored): bool => $this->store->increment($key) !== null || !isset($this->store->fetch([$key])[$key]));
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
        $hits = $this->load($keys);
        $items = [];

        foreach ($keys as $key) {
            $hit = $hits[$key] ?? null;
            $items[$key] = $hit === null ? Items::miss($key, $this->clock, $this->defaultLifetime) : $this->item($key, $hit[0], $hit[1]);

            if ($observe) {
                $this->observe($key, $hit !== null);
            }
        }

        return $items;
    }

    /**
     * @param list<string> $keys
     * @return array<array-key, array{Entry, mixed}>
     */
    private function load(array $keys): array
    {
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
        $hits = [];

        foreach ($entries as $key => $entry) {
            $hit = $this->valid($entry, $counters);

            if ($hit !== null) {
                $hits[$key] = $hit;
            }
        }

        return $hits;
    }

    /**
     * @return array{Entry, mixed}|null
     */
    private function one(string $key): ?array
    {
        $entry = $this->deferred[$key] ?? $this->store->fetch([$key])[$key] ?? null;

        return $entry instanceof Entry ? $this->valid($entry, $entry->tags === [] ? [] : $this->counters([$entry])) : null;
    }

    /**
     * @param array<array-key, Entry|int> $counters
     * @return array{Entry, mixed}|null
     */
    private function valid(Entry $entry, array $counters): ?array
    {
        if ($entry->expiresAt !== null && $entry->expiresAt <= (float) $this->clock->now()->format('U.u')) {
            return null;
        }

        if (!self::current($entry, $counters)) {
            return null;
        }

        [$unpacked, $value] = Codec::unpack($entry);

        return $unpacked ? [$entry, $value] : null;
    }

    private function item(string $key, Entry $entry, mixed $value): CacheItem
    {
        return Items::hit($key, $value, $entry->expiresAt === null ? null : self::time($entry->expiresAt, $this->clock->now()->getTimezone()), $entry->tags === [] ? [] : array_map(strval(...), array_keys($entry->tags)), $this->clock, $this->defaultLifetime);
    }

    private function observe(string $key, bool $hit): void
    {
        $this->dispatcher?->dispatch($hit ? new CacheHit($this->namespace, $key) : new CacheMiss($this->namespace, $key));
    }

    private function flight(string $key): string
    {
        return $this->store->scope() . "\0" . $this->namespace . "\0" . $key;
    }

    /**
     * @param callable(CacheItem): mixed $compute
     */
    private function compute(string $key, callable $compute, bool $locked, bool $early): mixed
    {
        $flight = $this->flight($key);
        InFlight::begin($flight);

        try {
            $item = Items::miss($key, $this->clock, $this->defaultLifetime);
            $started = hrtime(true);
            $value = $compute($item);
            $seconds = (float) (hrtime(true) - $started) / 1e9;
            $this->write($item->set($value), $seconds);
            $this->dispatcher?->dispatch(new ValueComputed($this->namespace, $key, $seconds, $early));

            return $value;
        } finally {
            InFlight::end($flight);

            if ($locked) {
                $this->store->unlock($key);
            }
        }
    }

    private function early(Entry $entry, float $beta): bool
    {
        if ($beta === INF) {
            return true;
        }

        if ($entry->expiresAt === null || $beta === 0.0) {
            return false;
        }

        $random = $this->randomizer->getFloat(0.0, 1.0, IntervalBoundary::OpenClosed);

        return (float) $this->clock->now()->format('U.u') - $entry->delta * $beta * log($random) >= $entry->expiresAt;
    }

    private function entry(CacheItemInterface $item, float $delta): ?Entry
    {
        $key = Keys::key($item->getKey());
        [$payload, $serialized] = Codec::pack($key, $item->get());
        $expiresAt = $item instanceof CacheItem ? $item->expiresAt : Items::miss($key, $this->clock, $this->defaultLifetime)->expiresAt;
        $tags = $item instanceof CacheItem ? $item->tags : [];

        $this->onSave?->__invoke($key, $item->get(), $expiresAt, $tags);

        $versions = $this->versions($tags);

        return $versions === null ? null : new Entry($payload, $serialized, $expiresAt instanceof DateTimeImmutable ? (float) $expiresAt->format('U.u') : null, $delta, $versions);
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
    private function persist(array $entries, Operation $operation): bool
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
    private function failed(array $keys, Operation $operation): void
    {
        $this->dispatcher?->dispatch(new CacheWriteFailed($this->namespace, $keys, $operation));
    }

    private static function time(float $timestamp, DateTimeZone $timezone): ?DateTimeImmutable
    {
        $time = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $timestamp));

        return $time === false ? null : $time->setTimezone($timezone);
    }
}
