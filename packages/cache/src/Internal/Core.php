<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

use Closure;
use DateInterval;
use DateTimeImmutable;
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
use PsrComponents\Clock\SystemClock;
use PsrComponents\Clock\Waiting;
use Random\IntervalBoundary;
use Random\Randomizer;

/**
 * @internal
 * @psalm-import-type Entry from Store
 */
final class Core
{
    private const string TAG = 'tag@';

    /** @var array<array-key, Entry> */
    private array $deferred = [];

    private readonly bool $system;

    /** @var Closure(string): CacheItem */
    private readonly Closure $miss;

    /** @var Closure(string, mixed, ?float, array<array-key, int>): CacheItem */
    private readonly Closure $hit;

    /** @var Closure(CacheItem): (float|false|null) */
    private readonly Closure $expiry;

    /** @var Closure(string, mixed): CacheItem */
    private readonly Closure $plain;

    private readonly bool $exact;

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

        $this->system = $clock instanceof SystemClock;
        [$this->miss, $this->hit, $this->expiry, $this->plain] = Items::factory($clock, $defaultLifetime);
        $this->exact = $store instanceof MemoryStore;
    }

    public function __destruct()
    {
        $this->commit();
    }

    public function fetch(string $key, mixed $default = null): mixed
    {
        if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
            throw Keys::invalid($key);
        }

        $value = null;
        $entry = $this->lookup($key, $value);

        if ($this->dispatcher instanceof EventDispatcherInterface) {
            $this->observe($key, $entry !== null);
        }

        return $entry === null ? $default : $value;
    }

    /**
     * @param array<array-key, string> $keys
     * @return iterable<string, mixed>
     */
    public function fetchMany(array $keys, mixed $default = null): iterable
    {
        $keys = self::keys($keys);
        $values = [];

        if ($keys !== []) {
            $this->load($keys, $values);
        }

        if ($this->dispatcher instanceof EventDispatcherInterface) {
            foreach ($keys as $key) {
                $this->observe($key, array_key_exists($key, $values));
            }
        }

        return (static function () use ($keys, $values, $default): iterable {
            foreach ($keys as $key) {
                yield $key => array_key_exists($key, $values) ? $values[$key] : $default;
            }
        })();
    }

    public function put(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
            throw Keys::invalid($key);
        }

        if (!$this->onSave instanceof Closure && !$ttl instanceof DateInterval) {
            if ($ttl !== null && $ttl <= 0) {
                return $this->deleteItems([$key]);
            }

            $serialized = !Codec::plain($key, $value);
            $payload = $serialized ? Codec::freeze($key, $value) : $value;
            $now = $this->now();
            $lifetime = $ttl ?? $this->defaultLifetime;
            unset($this->deferred[$key]);

            return $this->persistOne($key, self::record($payload, $serialized, $lifetime === null ? null : $now + (float) $lifetime, 0.0, []), $now, Operation::Save);
        }

        if ($ttl === null) {
            return $this->write(($this->miss)($key)->set($value), 0.0);
        }

        $now = DateTimeImmutable::createFromInterface($this->clock->now());
        $until = $ttl instanceof DateInterval ? $now->add($ttl) : $now->modify("+{$ttl} seconds");

        if ($until <= $now) {
            return $this->deleteItems([$key]);
        }

        return $this->write(($this->miss)($key)->set($value)->expiresAt($until), 0.0);
    }

    /**
     * @param array<array-key, mixed> $values
     */
    public function putMany(array $values, int|DateInterval|null $ttl = null): bool
    {
        $keys = self::keys(array_map(strval(...), array_keys($values)));

        if ($this->onSave instanceof Closure) {
            foreach ($values as $key => $value) {
                if (!Codec::plain((string) $key, $value)) {
                    Codec::freeze((string) $key, $value);
                }
            }

            $saved = true;

            foreach ($values as $key => $value) {
                $saved = $this->put((string) $key, $value, $ttl) && $saved;
            }

            return $saved;
        }

        if ($ttl instanceof DateInterval) {
            $from = DateTimeImmutable::createFromInterface($this->clock->now());
            $now = (float) $from->format('U.u');
            $expiresAt = (float) $from->add($ttl)->format('U.u');
        } else {
            $now = $this->now();
            $lifetime = $ttl ?? $this->defaultLifetime;
            $expiresAt = $lifetime === null ? null : $now + (float) $lifetime;
        }

        if ($expiresAt !== null && $expiresAt <= $now) {
            return $this->deleteItems($keys);
        }

        $entries = [];

        foreach ($values as $key => $value) {
            $serialized = !Codec::plain((string) $key, $value);
            $entries[$key] = self::record($serialized ? Codec::freeze((string) $key, $value) : $value, $serialized, $expiresAt, 0.0, []);
        }

        foreach ($keys as $key) {
            unset($this->deferred[$key]);
        }

        return $entries === [] || $this->persist($entries, Operation::Save);
    }

    public function getItem(string $key): CacheItem
    {
        if ($this->exact) {
            $entry = $this->deferred[$key] ?? $this->store->one($key);

            if (is_array($entry) && !$this->dispatcher instanceof EventDispatcherInterface && !isset($entry[4]) && !($entry[1] ?? false)) {
                $expiresAt = $entry[2] ?? null;

                if ($expiresAt === null) {
                    return ($this->plain)($key, $entry[0]);
                }

                if ($expiresAt > ($this->system ? microtime(true) : (float) $this->clock->now()->format('U.u'))) {
                    return ($this->hit)($key, $entry[0], $expiresAt, []);
                }
            }

            if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
                throw Keys::invalid($key);
            }
        } else {
            if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
                throw Keys::invalid($key);
            }

            $entry = $this->deferred[$key] ?? $this->store->one($key);
        }
        $value = null;

        if (is_array($entry)) {
            $expiresAt = $entry[2] ?? null;

            if (($expiresAt !== null && $expiresAt <= ($this->system ? microtime(true) : (float) $this->clock->now()->format('U.u'))) || (($entry[4] ?? []) !== [] && !$this->tagged($entry))) {
                $entry = null;
            } elseif (!($entry[1] ?? false)) {
                $value = $entry[0];
            } else {
                $ok = false;
                $value = Codec::thaw($entry[0], $ok);
                $entry = $ok ? $entry : null;
            }
        } else {
            $entry = null;
        }

        if ($this->dispatcher instanceof EventDispatcherInterface) {
            $this->observe($key, $entry !== null);
        }

        return $entry === null ? ($this->miss)($key) : ($this->hit)($key, $value, $entry[2] ?? null, $entry[4] ?? []);
    }

    /**
     * @param array<array-key, string> $keys
     * @return iterable<string, CacheItem>
     */
    public function getItems(array $keys): iterable
    {
        $keys = self::keys($keys);
        $items = $keys === [] ? [] : $this->read($keys);

        return (static function () use ($keys, $items): iterable {
            foreach ($keys as $key) {
                yield $key => $items[$key];
            }
        })();
    }

    public function hasItem(string $key): bool
    {
        $value = null;

        return $this->lookup(Keys::key($key), $value) !== null;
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

        if ($entry === null) {
            $this->failed([$key], Operation::Save);

            return false;
        }

        return $this->persistOne($key, $entry, $this->now(), Operation::Save);
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        $key = $item->getKey();
        $entry = $this->entry($item, 0.0);

        if ($entry === null) {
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
     * @param Closure(CacheItem): mixed $compute
     * @throws InvalidBeta
     */
    public function get(string $key, Closure $compute, float $beta = 1.0): mixed
    {
        if (is_nan($beta) || $beta < 0.0) {
            throw new InvalidBeta($beta);
        }

        if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
            throw Keys::invalid($key);
        }

        $value = null;
        $entry = $this->lookup($key, $value);

        if ($this->dispatcher instanceof EventDispatcherInterface) {
            $this->observe($key, $entry !== null);
        }

        if ($entry !== null) {
            if ((!isset($entry[2]) && $beta !== INF) || !$this->early($entry, $beta) || InFlight::busy($this->flight($key)) || !$this->store->lock($key)) {
                return $value;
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
                if ($this->lookup($key, $value) !== null) {
                    $this->store->unlock($key);

                    return $value;
                }

                return $this->compute($key, $compute, true, false);
            }

            $deadline ??= $this->clock->now()->modify(sprintf('+%d microseconds', (int) round($this->lockTimeout * 1_000_000.0)));

            if ($this->clock->now() >= $deadline || !Waiting::wait($this->clock, 0.01)) {
                return $this->compute($key, $compute, false, false);
            }

            if ($this->lookup($key, $value) !== null) {
                return $value;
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
     * @param array<array-key, mixed> $keys
     * @return list<string>
     */
    private static function keys(array $keys): array
    {
        $valid = [];

        foreach ($keys as $key) {
            if (!is_string($key)) {
                Keys::each($valid);

                throw Keys::type($key);
            }

            $valid[] = $key;
        }

        if (in_array('', $valid, true) || strpbrk(implode('', $valid), Keys::RESERVED) !== false) {
            Keys::each($valid);
        }

        return $valid;
    }

    /**
     * @param list<string> $keys
     * @return array<array-key, CacheItem>
     */
    private function read(array $keys): array
    {
        $values = [];
        $entries = $this->load($keys, $values);
        $items = [];

        foreach ($keys as $key) {
            $entry = $entries[$key] ?? null;
            $items[$key] = $entry === null ? ($this->miss)($key) : $this->item($key, $entry, $values[$key]);

            if ($this->dispatcher instanceof EventDispatcherInterface) {
                $this->observe($key, $entry !== null);
            }
        }

        return $items;
    }

    /**
     * @param list<string> $keys
     * @param array<array-key, mixed> $values
     * @param-out array<array-key, mixed> $values
     * @return array<array-key, Entry>
     */
    private function load(array $keys, array &$values): array
    {
        if ($this->deferred === []) {
            $found = $this->store->fetch($keys);
        } else {
            $found = [];
            $fetch = [];

            foreach ($keys as $key) {
                if (isset($this->deferred[$key])) {
                    $found[$key] = $this->deferred[$key];
                } else {
                    $fetch[] = $key;
                }
            }

            if ($fetch !== []) {
                $found += $this->store->fetch($fetch);
            }
        }

        $entries = [];
        $tagged = false;

        foreach ($found as $key => $entry) {
            if (is_array($entry)) {
                $entries[$key] = $entry;
                $tagged = $tagged || ($entry[4] ?? []) !== [];
            }
        }

        $counters = $tagged ? $this->counters($entries) : [];
        $now = null;
        $hits = [];

        foreach ($entries as $key => $entry) {
            $expiresAt = $entry[2] ?? null;

            if ($expiresAt !== null && $expiresAt <= ($now ??= $this->now())) {
                continue;
            }

            if (($entry[4] ?? []) !== [] && !self::current($entry, $counters)) {
                continue;
            }

            if (!($entry[1] ?? false)) {
                $values[$key] = $entry[0];
                $hits[$key] = $entry;

                continue;
            }

            $ok = false;
            $value = Codec::thaw($entry[0], $ok);

            if ($ok) {
                $values[$key] = $value;
                $hits[$key] = $entry;
            }
        }

        return $hits;
    }

    /**
     * @param-out mixed $value
     * @return Entry|null
     */
    private function lookup(string $key, mixed &$value): ?array
    {
        $entry = $this->deferred[$key] ?? $this->store->one($key);

        if (!is_array($entry)) {
            return null;
        }

        $expiresAt = $entry[2] ?? null;

        if ($expiresAt !== null && $expiresAt <= $this->now()) {
            return null;
        }

        if (($entry[4] ?? []) !== [] && !$this->tagged($entry)) {
            return null;
        }

        if (!($entry[1] ?? false)) {
            $value = $entry[0];

            return $entry;
        }

        $ok = false;
        $value = Codec::thaw($entry[0], $ok);

        return $ok ? $entry : null;
    }

    /**
     * @param Entry $entry
     */
    private function tagged(array $entry): bool
    {
        $tags = $entry[4] ?? [];

        if (count($tags) === 1) {
            $tag = array_key_first($tags);

            return $this->store->one(self::TAG . $tag) === $tags[$tag];
        }

        return self::current($entry, $this->counters([$entry]));
    }

    private function now(): float
    {
        return $this->system ? microtime(true) : (float) $this->clock->now()->format('U.u');
    }

    /**
     * @param Entry $entry
     */
    private function item(string $key, array $entry, mixed $value): CacheItem
    {
        return ($this->hit)($key, $value, $entry[2] ?? null, $entry[4] ?? []);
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
     * @param Closure(CacheItem): mixed $compute
     */
    private function compute(string $key, Closure $compute, bool $locked, bool $early): mixed
    {
        $flight = $this->flight($key);
        InFlight::begin($flight);

        try {
            $item = ($this->miss)($key);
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

    /**
     * @param Entry $entry
     */
    private function early(array $entry, float $beta): bool
    {
        if ($beta === INF) {
            return true;
        }

        $expiresAt = $entry[2] ?? null;

        if ($expiresAt === null || $beta === 0.0) {
            return false;
        }

        $now = $this->now();
        $window = ($entry[3] ?? 0.0) * $beta;

        if ($expiresAt - $now > $window * 40.0) {
            return false;
        }

        $random = $this->randomizer->getFloat(0.0, 1.0, IntervalBoundary::OpenClosed);

        return $now - $window * log($random) >= $expiresAt;
    }

    /**
     * @return Entry|null
     */
    private function entry(CacheItemInterface $item, float $delta): ?array
    {
        if (!$item instanceof CacheItem) {
            Keys::key($item->getKey());

            return null;
        }

        $key = $item->getKey();
        $value = $item->get();
        $serialized = !Codec::plain($key, $value);
        $payload = $serialized ? Codec::freeze($key, $value) : $value;
        $expiresAt = ($this->expiry)($item);

        if ($expiresAt === false) {
            $expiresAt = $this->defaultLifetime === null ? null : $this->now() + (float) $this->defaultLifetime;
        }

        $tags = $item->tags;

        $this->onSave?->__invoke($key, $value, $item->expiresAt, $tags);

        $versions = $tags === [] ? [] : $this->versions($tags);

        return $versions === null ? null : self::record($payload, $serialized, $expiresAt, $delta, $versions);
    }

    /**
     * @param array<array-key, int> $tags
     * @return Entry
     */
    private static function record(mixed $payload, bool $serialized, ?float $expiresAt, float $delta, array $tags): array
    {
        if ($tags !== []) {
            return [$payload, $serialized, $expiresAt, $delta, $tags];
        }

        if ($serialized || $expiresAt !== null || $delta !== 0.0) {
            return [$payload, $serialized, $expiresAt, $delta];
        }

        return [$payload];
    }

    /**
     * @param non-empty-list<string> $tags
     * @return array<array-key, int>|null
     */
    private function versions(array $tags): ?array
    {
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
            foreach (array_keys($entry[4] ?? []) as $tag) {
                $keys[self::TAG . $tag] = true;
            }
        }

        return $this->store->fetch(array_map(strval(...), array_keys($keys)));
    }

    /**
     * @param Entry $entry
     * @param array<array-key, Entry|int> $counters
     */
    private static function current(array $entry, array $counters): bool
    {
        foreach ($entry[4] ?? [] as $tag => $version) {
            if (($counters[self::TAG . $tag] ?? null) !== $version) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<array-key, Entry> $entries
     */
    private function persist(array $entries, Operation $operation): bool
    {
        $now = $this->now();
        $live = [];
        $dead = [];

        foreach ($entries as $key => $entry) {
            $expiresAt = $entry[2] ?? null;

            if ($expiresAt !== null && $expiresAt <= $now) {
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
     * @param Entry $entry
     */
    private function persistOne(string $key, array $entry, float $now, Operation $operation): bool
    {
        $expiresAt = $entry[2] ?? null;
        $live = $expiresAt === null || $expiresAt > $now;

        if (!($live ? $this->store->store([$key => $entry], $now) : $this->store->delete([$key]))) {
            $this->failed([$key], $operation);

            return false;
        }

        if ($live) {
            $this->dispatcher?->dispatch(new CacheWritten($this->namespace, $key));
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
}
