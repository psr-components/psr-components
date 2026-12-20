@verbatim
## psr-components/simple-cache

A PSR-16 simple cache for PHP 8.5 over any PSR-6 pool. Over the pools from psr-components/cache it reads and writes values directly, without building PSR-6 items.

### Quickstart

<code-snippet name="Quickstart" lang="php">
use PsrComponents\Cache\FilesystemPool;
use PsrComponents\SimpleCache\SimpleCache;

$cache = new SimpleCache(new FilesystemPool(namespace: 'weather'));

$cache->set('forecast.oslo', $forecast, 600);
$forecast = $cache->get('forecast.oslo');
</code-snippet>

With no pool, `new SimpleCache()` keeps the 1,000 most recently used entries in memory for the life of the process.

### Usage

- A cached `null` or `false` is a hit, so `get()` returns it instead of your default. Call `has()` to tell it from a miss.
- A TTL of `0`, a negative number or a `DateInterval` that doesn't point forward deletes the key.
- `getMultiple()` returns an iterable with the keys in the order you asked, not an array.
- `setMultiple()` checks every value first, so one holding a closure or a resource throws `ValueNotSerializable` and nothing is written.
- Writes return `false` when the pool fails. Any other exception from a third-party pool reaches you unchanged.
- For a value computed once under concurrent misses, or for tags, use a [psr-components/cache](https://github.com/psr-components/cache) pool directly. It can share its storage with a `SimpleCache`.

### Testing

<code-snippet name="Testing with FakeSimpleCache" lang="php">
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\SimpleCache\Testing\FakeSimpleCache;
use PsrComponents\SimpleCache\Testing\Written;

$cache = new FakeSimpleCache(new FakeClock('2026-01-01 09:00:00'));
$weather = new WeatherClient($cache);

$weather->forecast('Oslo');
$weather->forecast('Oslo');

$cache->assertWritten('forecast.Oslo', fn (Written $written): bool => $written->expiresAt !== null, times: 1);
</code-snippet>

`FakeSimpleCache` behaves like `SimpleCache` and also offers `assertNotWritten()`, `assertNothingWritten()`, `assertDeleted()` and `assertCleared()`.

### Best practices

- Type your code against `Psr\SimpleCache\CacheInterface` rather than psr-components classes, so any PSR-16 implementation can replace this one.
- In tests, use `PsrComponents\SimpleCache\Testing\FakeSimpleCache` instead of a mock, and check what your code did with its `assert*()` methods.
- Catch the specific exceptions in `PsrComponents\SimpleCache\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
