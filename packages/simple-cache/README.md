# psr-components/simple-cache

**A PSR-16 simple cache for PHP 8.5 over any PSR-6 pool, with a fake.**

An SDK that caches an access token or a discovery document wants the smallest cache interface there is: `get`, `set` and a lifetime. PSR-16 is that interface, and this package is one implementation of it: `SimpleCache`, which works with no setup and runs over any PSR-6 pool the app already has, and `FakeSimpleCache`, which shows in tests what was written. Over the pools from [psr-components/cache](https://github.com/psr-components/cache), it reads and writes values straight through the pool without building PSR-6 items.

It's part of [psr-components](https://github.com/psr-components/psr-components), a suite of lightning-fast PSR implementations for modern PHP applications.

- [Installation](#installation)
- [Quickstart](#quickstart)
- [Core concepts](#core-concepts)
- [Testing](#testing)
- [Errors](#errors)
- [Next steps](#next-steps)

## Installation

```bash
composer require psr-components/simple-cache
```

Requires PHP 8.5 or newer. The package depends on `psr/simple-cache`, `psr/cache`, `psr/clock`, `psr-components/cache` and `psr-components/clock`, and declares `psr/simple-cache-implementation`, so libraries that ask for "any PSR-16 implementation" accept it.

## Quickstart

An SDK takes any PSR-16 cache and falls back to a `SimpleCache` of its own:

```php
use Psr\SimpleCache\CacheInterface;
use PsrComponents\SimpleCache\SimpleCache;

final readonly class WeatherClient
{
    private CacheInterface $cache;

    public function __construct(private WeatherApi $api, ?CacheInterface $cache = null)
    {
        $this->cache = $cache ?? new SimpleCache();
    }

    public function forecast(string $city): array
    {
        $forecast = $this->cache->get("forecast.{$city}");

        if ($forecast === null) {
            $forecast = $this->api->forecast($city);
            $this->cache->set("forecast.{$city}", $forecast, 600);
        }

        return $forecast;
    }
}
```

The app that uses it hands over a cache that outlives the request:

```php
use PsrComponents\Cache\FilesystemPool;
use PsrComponents\SimpleCache\SimpleCache;

$weather = new WeatherClient($api, new SimpleCache(new FilesystemPool(namespace: 'weather')));
```

## Core concepts

### `SimpleCache` and its pool

`SimpleCache` implements PSR-16's `CacheInterface`: `SimpleCache::get()`, `SimpleCache::set()`, `SimpleCache::delete()`, `SimpleCache::has()`, `SimpleCache::clear()`, `SimpleCache::getMultiple()`, `SimpleCache::setMultiple()` and `SimpleCache::deleteMultiple()`. It takes one argument, the PSR-6 pool that stores the entries:

| Pool | Keeps entries | Use it for |
| --- | --- | --- |
| `MemoryPool` (the default) | in the process, 1000 entries by default, least recently used out first | a default that needs no setup, long-running workers, per-request memoization |
| `ApcuPool` | in APCu shared memory, across PHP processes on the host | the fastest cache shared by PHP-FPM workers |
| `FilesystemPool` | in files, across processes and restarts | anything that should survive a restart |
| any other PSR-6 pool | wherever it keeps them | Redis, Memcached, or a framework's cache |

`new SimpleCache()` builds a `MemoryPool`, whose 1000-entry bound keeps a long-running worker's memory flat; an evicted entry costs only a miss. The pools and their options are described in [psr-components/cache](https://github.com/psr-components/cache#choosing-a-pool).

Over the pools from psr-components/cache, `SimpleCache` reads through `Cache::fetch()` and `Cache::fetchMany()` and writes through `Cache::put()`, without building PSR-6 items, so a write never reads the key first or reports a hit or a miss. Over any other pool it uses PSR-6 items: `getItem()` and `isHit()` to read, and `save()`, or `saveDeferred()` and `commit()`, to write.

### Lifetimes

`set()` and `setMultiple()` take a TTL:

- `null` keeps the entry for the pool's default lifetime, or until it's deleted or evicted when the pool has none.
- A positive integer is a lifetime in seconds.
- A `DateInterval` is added to the current time.
- `0`, a negative integer, or a `DateInterval` that is zero or points back in time deletes the key instead, and returns whether the delete succeeded.

### Hits, misses and `null`

A cached `null` or `false` is a hit: `get()` returns it, not your default. To tell a cached `null` from a miss, call `has()` or pass a default that can't be a cached value.

`getMultiple()` returns an iterable with the keys in the order you asked for them, each once, with your default for misses. It validates the keys and reads the pool when you call it; iterating only hands back the results. Its declared type is PSR-16's `iterable`, so read it with `foreach` or `iterator_to_array()` rather than generator methods. Numeric keys such as `'123'` stay strings, which an array can't do. `setMultiple()` accepts integer keys and stores them as strings.

### Values

Anything serializable can be cached. `setMultiple()` checks every value before it writes anything, so a call that throws `ValueNotSerializable` writes nothing. Over the psr-components pools, `set()` throws `ValueNotSerializable` too. Over a pool that refuses such a value by returning `false`, `set()` returns `false`.

### Failures

Keys are checked before the pool is called: they must be non-empty strings without `{}()/\@:`, of any length. A bad key throws `InvalidKey`, from the `*Multiple` methods before any key is read, written, or deleted. If a pool rejects a key itself, that becomes `InvalidKey` with the pool's exception as its previous exception, naming the rejected key when the pool says which one.

Writes return `false` when the pool couldn't store or delete; the psr-components pools also read a broken entry or an unreachable store as a miss. Any other exception from a third-party pool reaches you unchanged.

### When to use `Cache` instead

PSR-16 has no way to compute a missing value once for many concurrent requests, or to drop related entries together. When you need either, use a psr-components/cache pool directly: `Cache::get()` prevents stampedes, and `Cache::invalidateTags()` invalidates by tag. Both can share a pool with a `SimpleCache`.

### Performance

The benchmarks compare `SimpleCache` with symfony/cache 8.2's `Psr16Cache`, reading or writing a small array: over `MemoryPool` and `ArrayAdapter` unless the operation names another store, over `ApcuPool` and `ApcuAdapter` in APCu, and over `FilesystemPool` and `FilesystemAdapter` on the filesystem. Rows that end in "with a TTL" read or write a value that expires in an hour. CI fails a change that makes psr-components take more than 1.10 times Symfony's time on any of them. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, Linux on Apple silicon), on 2026-12-20:

| Operation | psr-components | Symfony |
|---|---|---|
| `get()` hit | 0.19 μs | 0.26 μs |
| `get()` hit, with a TTL | 0.23 μs | 0.29 μs |
| `get()` miss | 0.17 μs | 0.24 μs |
| `set()` | 0.48 μs | 0.89 μs |
| `set()`, with a TTL | 0.50 μs | 0.96 μs |
| `getMultiple()` of ten keys | 2.47 μs | 2.90 μs |
| `get()` hit in APCu | 0.42 μs | 0.50 μs |
| `get()` hit on the filesystem | 3.44 μs | 3.80 μs |

## Testing

`Testing\FakeSimpleCache` is a `SimpleCache` over the fake pool from psr-components/cache, so it validates keys and expires entries exactly as the real one does. It also records what the code under test asked for:

```php
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\SimpleCache\Testing\FakeSimpleCache;
use PsrComponents\SimpleCache\Testing\Written;

it('caches a forecast for ten minutes', function (): void {
    $clock = new FakeClock('2026-01-01 09:00:00');
    $cache = new FakeSimpleCache($clock);
    $weather = new WeatherClient(new StubWeatherApi(), $cache);

    $weather->forecast('Oslo');
    $weather->forecast('Oslo');
    $cache->assertWritten('forecast.Oslo', fn (Written $written): bool => $written->value !== [] && $written->expiresAt !== null, times: 1);

    $clock->advance(601);
    $weather->forecast('Oslo');
    $cache->assertWritten('forecast.Oslo', times: 2);
});
```

`FakeSimpleCache::written()` returns every write in order as a `Written` record: `Written::$key`, `Written::$value` (a copy taken at the time) and `Written::$expiresAt` (`null` for no TTL). `FakeSimpleCache::deleted()` returns every deleted key in order and `FakeSimpleCache::cleared()` the number of `clear()` calls. A write with a TTL in the past counts as a delete, a call that throws records nothing, and `FakeSimpleCache::reset()` forgets everything recorded.

- `FakeSimpleCache::assertWritten()` passes when the key was written, with `$match` receiving each `Written` record for the key and `$times` counting the writes that match.
- `FakeSimpleCache::assertNotWritten()` takes the same key and match and passes when no write matches, and `FakeSimpleCache::assertNothingWritten()` when nothing was written.
- `FakeSimpleCache::assertDeleted()` passes when `delete()`, `deleteMultiple()` or a write with a past TTL removed the key, `$times` times if you pass it.
- `FakeSimpleCache::assertCleared()` passes when `clear()` was called, `$times` times if you pass it.

`SimpleCache` passes the PSR-16 tests of [cache/integration-tests](https://github.com/php-cache/integration-tests), the PHP Cache project's suite for PSR-6 and PSR-16 implementations, over each pool from psr-components/cache and over a PSR-6 pool from outside the suite, and so does `FakeSimpleCache`.

A failed assertion throws `AssertionFailed`, which PHPUnit reports as a failure, with everything that was written in the message. A passing one counts as an assertion when PHPUnit is loaded. An expectation that can never pass, a negative `$times` or a `$match` that returns something other than a boolean, throws `InvalidExpectation`; `InvalidExpectation::$expectation` names the argument.

## Errors

| Exception | Extends | Thrown when | Context |
| --- | --- | --- | --- |
| `InvalidKey` | `InvalidArgumentException`, `Psr\SimpleCache\InvalidArgumentException` | a key is empty, holds one of `{}()/\@:`, isn't a string, or the pool rejected it | `InvalidKey::$key`, `InvalidKey::$reason` |
| `ValueNotSerializable` | `InvalidArgumentException`, `Psr\SimpleCache\InvalidArgumentException` | a value holds a closure or a resource | `ValueNotSerializable::$key`, `ValueNotSerializable::$type` |
| `InvalidExpectation` | `InvalidArgumentException` | a `FakeSimpleCache` assertion can never be met | `InvalidExpectation::$expectation`: `times` or `match` |
| `AssertionFailed` | `AssertionError` | a `FakeSimpleCache` assertion failed | the message lists every write |

`InvalidKey` and `ValueNotSerializable` live in `PsrComponents\SimpleCache\Exceptions`; `InvalidExpectation` and `AssertionFailed` live in `PsrComponents\SimpleCache\Testing`. Each message names the key or value at fault and what to change. The package throws the exceptions in `PsrComponents\SimpleCache\Exceptions` itself, so their constructors are marked `@internal` and aren't part of the public API.

## Next steps

- Read the [PSR-16 specification](https://www.php-fig.org/psr/psr-16/) for the full interface contract.
- Pick a pool, or reach for stampede protection and tags, in [psr-components/cache](https://github.com/psr-components/cache).
- Expire entries in tests with the `FakeClock` from [psr-components/clock](https://github.com/psr-components/clock).
- Read the [psr-components overview](https://github.com/psr-components/psr-components) for the rest of the suite.
- Read the [changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) for what each release changed.
- Report problems or ask questions in the [monorepo issue tracker](https://github.com/psr-components/psr-components/issues), and report a security vulnerability privately as the [security policy](https://github.com/psr-components/psr-components/security/policy) describes.

---

Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE), at your option.
