# psr-components/simple-cache

**A PSR-16 cache for PHP 8.5 over any PSR-6 pool.** Over the pools of [psr-components/cache](https://github.com/psr-components/cache) it reads and writes values directly, without building PSR-6 items.

- **Fast.** `set()` takes 0.48 μs, against 0.90 μs for symfony/cache's `Psr16Cache`. It is faster on every benchmark ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#simple-cache)).
- **All or nothing.** `setMultiple()` checks every value first, so one bad value writes nothing.
- **A fake with a clock.** `FakeSimpleCache` behaves like `SimpleCache`, takes a `FakeClock`, and asserts on what your code wrote, deleted, and cleared.

## Installation

```bash
composer require psr-components/simple-cache
```

## Quickstart

```php
use PsrComponents\Cache\FilesystemPool;
use PsrComponents\SimpleCache\SimpleCache;

$cache = new SimpleCache(new FilesystemPool(namespace: 'weather'));

$cache->set('forecast.oslo', $forecast, 600);
$forecast = $cache->get('forecast.oslo');
```

With no pool, `new SimpleCache()` keeps the 1,000 most recently used entries in the process.

## Usage

- A cached `null` or `false` is a hit, so `get()` returns it instead of your default. Call `has()` to tell it from a miss.
- A TTL of `0`, a negative number or a `DateInterval` that doesn't point forward deletes the key.
- `getMultiple()` returns an iterable with the keys in the order you asked, not an array.
- `setMultiple()` checks every value first, so one holding a closure or a resource throws `ValueNotSerializable` and nothing is written.
- Writes return `false` when the pool fails. Any other exception from a third-party pool reaches you unchanged.
- For a value computed once under concurrent misses, or for tags, use a [psr-components/cache](https://github.com/psr-components/cache) pool directly. It can share its storage with a `SimpleCache`.

## Testing

```php
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\SimpleCache\Testing\FakeSimpleCache;
use PsrComponents\SimpleCache\Testing\Written;

$cache = new FakeSimpleCache(new FakeClock('2026-01-01 09:00:00'));
$weather = new WeatherClient($cache);

$weather->forecast('Oslo');
$weather->forecast('Oslo');

$cache->assertWritten('forecast.Oslo', fn (Written $written): bool => $written->expiresAt !== null, times: 1);
```

`FakeSimpleCache` behaves like `SimpleCache` and also has `assertNotWritten()`, `assertNothingWritten()`, `assertDeleted()` and `assertCleared()`.

## Errors

| Exception              | Thrown when                                                        |
| ---------------------- | ------------------------------------------------------------------ |
| `InvalidKey`           | a key is empty, contains one of `{}()/\@:`, or the pool rejects it |
| `ValueNotSerializable` | a value holds a closure or a resource                              |

Both extend `InvalidArgumentException` and implement `Psr\SimpleCache\InvalidArgumentException`.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/simple-cache/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
