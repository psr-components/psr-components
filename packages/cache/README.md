# psr-components/cache

**PSR-6 cache pools for PHP 8.5 (memory, filesystem, and APCu) with tags, stampede protection, and a fake.**

An SDK that caches an access token or a slow lookup shouldn't make its users pick a cache: it accepts whatever PSR-6 pool the app hands it and needs a default that works with no setup. What it needs from a cache package is that default, a `get()` that computes a missing value once instead of once per request, tags to drop related entries together, failures that never take the app down, and a fake to prove in tests what it cached. This package is those: three pools behind one `Cache` interface, and `FakeCache`, which runs on the same core and asserts on what was saved.

It's part of [psr-components](https://github.com/psr-components/psr-components), a suite of lightning-fast PSR implementations for modern PHP applications.

- [Installation](#installation)
- [Quickstart](#quickstart)
- [Core concepts](#core-concepts)
- [Testing](#testing)
- [Errors](#errors)
- [Next steps](#next-steps)

## Installation

```bash
composer require psr-components/cache
```

Requires PHP 8.5 or newer. The package depends on `psr/cache`, `psr/clock`, `psr/event-dispatcher` and `psr-components/clock`, and declares `psr/cache-implementation`, so libraries that ask for "any PSR-6 implementation" accept it. `ApcuPool` needs ext-apcu, and `FilesystemPool` with `trustGroup: true` needs ext-posix.

## Quickstart

```php
use PsrComponents\Cache\CacheItem;
use PsrComponents\Cache\FilesystemPool;

$cache = new FilesystemPool(namespace: 'my-app');

$product = $cache->get('product.42', function (CacheItem $item) use ($api): array {
    $item->expiresAfter(300);

    return $api->product(42);
});
```

`Cache::get()` returns the cached value, or calls the closure, saves what it returns, and returns that. When many requests miss the same key at once, one of them computes and the others wait for its result.

Code that accepts any PSR-6 pool uses the standard methods, which every pool here implements as the specification says:

```php
$item = $cache->getItem('product.42');

if (!$item->isHit()) {
    $cache->save($item->set($api->product(42))->expiresAfter(300));
}

$product = $item->get();
```

## Core concepts

### `Cache` and `CacheItem`

Every pool implements `Cache`, which extends PSR-6's `CacheItemPoolInterface` with `Cache::get()`, `Cache::invalidateTags()` and `Cache::fetch()`. `Cache::fetch()` returns the cached value, or the default you pass on a miss, without building an item: it's the fastest read when you only need the value. `Cache::fetchMany()` does the same for a list of keys, in one batched read, and returns them in the order you asked with the default for misses. `Cache::put()` writes a value with an optional lifetime (seconds or a `DateInterval`; `null` for the pool's default) without reading the key first; a lifetime of zero or less, or an interval in the past, deletes the key. Its items are `CacheItem`s, with PSR-6's `getKey()`, `get()`, `isHit()`, `set()`, `expiresAt()` and `expiresAfter()`, plus `tag()` and two read-only properties, `$item->tags` and `$item->expiresAt`. Only pools create items.

A hit is a hit whatever the value: `null`, `false`, `0`, `''` and `[]` are cached like anything else. Values must be serializable, and every pool stores a copy, so changing an object after `save()` doesn't change what the next `getItem()` returns. A value holding a closure, at any depth, or a resource throws `ValueNotSerializable` from `save()`, `saveDeferred()` and `get()`.

Keys and tags are non-empty strings without PSR-6's reserved characters `{}()/\@:`, of any length.

### Choosing a pool

| Pool | Keeps entries | Shared between | Use it for |
| --- | --- | --- | --- |
| `MemoryPool` | in the process, 1000 items by default | nothing: gone when the process ends | long-running workers, and per-request memoization |
| `ApcuPool` | in APCu shared memory | every PHP process on the host | the fastest cache that survives requests, on one server |
| `FilesystemPool` | in files under a directory | every process that can read the directory | a default that needs no extension or server |

All three take these named arguments, each with a default:

```php
new MemoryPool(
    namespace: '',
    defaultLifetime: null,
    maxItems: 1000,
    lockTimeout: 10.0,
    clock: new SystemClock(),
    dispatcher: null,
    randomizer: new Randomizer(),
);
```

`defaultLifetime` is the expiry in seconds for items you save without one, counted from the save, and `null` keeps them until they're deleted. `lockTimeout` is the longest `get()` waits for another caller's computation, in seconds. `clock` is any PSR-20 clock, and every expiry is measured on it. `randomizer` drives early recomputation (see below); tests pass a seeded one. `MemoryPool`'s `maxItems` bounds how many items it holds, 1000 by default, evicting the least recently used; pass `null` for no limit. The bound keeps a long-running worker's memory flat, and an evicted item costs only a miss. `ApcuPool` takes no extra arguments. `FilesystemPool` adds `directory` and `trustGroup`, described under [Filesystem security](#filesystem-security).

`ApcuPool` throws `ApcuUnavailable` when the extension isn't loaded, or is loaded but turned off; on the command line APCu also needs `apc.enable_cli=1`. `ApcuUnavailable::$extensionLoaded` says which.

### Expiry

`expiresAfter()` takes seconds or a `DateInterval` and `expiresAt()` takes a date; `null` for either means the pool's `defaultLifetime`. An item saved with an expiry already past is deleted instead. An expired item is a miss. `MemoryPool` drops expired items as it grows, but `FilesystemPool` leaves their files on disk until the key is saved again; call `FilesystemPool::prune()` from a scheduled job to delete expired files, along with lock files and temporary files that writes left behind. It returns how many expired entries it deleted.

### Tags

```php
$item = $cache->getItem('product.42')->set($product)->tag('products', 'vendor.7');
$cache->save($item);

$cache->invalidateTags('vendor.7');
```

`Cache::invalidateTags()` makes every item carrying any of the tags a miss. It costs the same however many items carry a tag: each tag has a version counter, every item records the versions of its tags when it's saved, and invalidating a tag increments its counter. Reading an item also reads its tags' counters in one batched call. `tag()` validates each tag and throws `InvalidTag`.

### Stampede protection

When a popular entry expires, every request that misses it would recompute it at once. `Cache::get()` prevents that two ways:

- **One computation per key.** On a miss, `get()` takes a lock on the key. The caller that gets it re-checks the cache, computes, saves and releases; the others poll, re-reading the cache every 10 milliseconds, and return the saved value as soon as it appears. After `lockTimeout` seconds they stop waiting and compute it themselves. In `ApcuPool` and `FilesystemPool` the lock works across processes; callers in one process wait for each other without touching it. A closure that throws releases the lock, saves nothing, and the exception reaches the caller unchanged.
- **Early recomputation.** On a hit, `get()` may recompute before the item expires, with a probability that rises as expiry nears and with how long the value took to compute last time (the XFetch algorithm). The caller that draws it recomputes and saves, while the others keep getting the cached value. `beta` scales how early: 1.0 is the default, 0 turns it off, a larger number recomputes earlier, and `INF` recomputes every time. A negative or NaN `beta` throws `InvalidBeta`.

Inside the closure, the item is the one being saved, so `expiresAfter()`, `expiresAt()` and `tag()` set its expiry and tags.

### Waiting inside fibers

Polling for another caller's result would freeze every fiber of an event loop, so `get()` waits through `Waiting::wait()` from [psr-components/clock](https://github.com/psr-components/clock). Outside fibers it blocks. Inside a `Client::concurrently()` batch from psr-components/http-client, or any scheduler registered with `Waiting::within()`, it suspends only its own fiber, so the batch keeps running and the fiber that computes can finish. Inside a fiber that no registered scheduler runs, `get()` doesn't wait: it computes the value itself.

### Namespaces

Pools with different `namespace`s on the same APCu or directory never see each other's items, even when one name starts with the other, and `clear()` removes only its own namespace, tag versions included. A namespace follows the rules for keys, except that it may be empty, and an invalid one throws `InvalidOption`.

### Filesystem security

Cached values are unserialized when they're read, so anyone who can write to the cache directory can run code in your app. `FilesystemPool` checks the directory once, when it's built:

- It creates its folders with mode `0700` and writes files with mode `0600`, through a temporary file and an atomic `rename()`. Each file records its key, so a file can only answer for the key it was written for.
- By default it throws `UnsafeDirectory` (`UnsafeDirectory::$directory` and `UnsafeDirectory::$reason`) when the directory belongs to another user, or its group or every user can write to it.
- With no `directory`, it uses `psr-components-cache-<uid>` in the system temporary directory, and also refuses that path when it's a symbolic link. When another user created it first, pass `directory:` with a path of your own; the pool never falls back to a random path, which would quietly stop sharing entries between requests.
- `trustGroup: true` lets the members of a group share one cache, such as a web server and a CLI user. It accepts a `directory` you pass that another user owns, or that its group can write, when that group is one of the process's groups. The pool then creates its folders with mode `2770` in the directory's group, so new files keep that group, and writes files with mode `0660`, so every member can read, write, and clear them. It needs ext-posix, and throws `PosixUnavailable` without it. A directory every user can write is always refused, and `trustGroup` never applies to the default path.
- A directory it can't create or write throws `DirectoryNotWritable` (`DirectoryNotWritable::$directory`).

Windows isn't supported: `FilesystemPool` relies on POSIX permissions, `flock()` and `rename()`, and throws `UnsupportedPlatform` (`UnsupportedPlatform::$os`) there. `MemoryPool` and `ApcuPool` work everywhere.

### When the storage fails

A cache failure never throws. `save()`, `saveDeferred()`, `commit()`, `deleteItem()`, `deleteItems()`, `clear()` and `invalidateTags()` return `false` when the storage refuses the write, and a full disk or an evicted APCu entry costs only a miss. `save()` and `saveDeferred()` also return `false` for an item from another PSR-6 pool, since PSR-6 gives no way to read that item's expiry; get the item from this pool instead. An unreadable or corrupt entry is a miss too. `Cache::get()` returns the value it computed even when saving it failed.

### Events

With a PSR-14 `dispatcher`, pools dispatch these events from `PsrComponents\Cache\Events`. Each carries the pool's `$namespace`.

| Event | When | Also carries |
| --- | --- | --- |
| `CacheHit` | a read found the key | `$key` |
| `CacheMiss` | a read didn't | `$key` |
| `CacheWritten` | an item was saved, or a value put | `$key` |
| `CacheWriteFailed` | a write returned `false` | `$keys`, and `$operation`, an `Operation`: `Operation::Save`, `Operation::Commit`, `Operation::Delete`, `Operation::Clear` or `Operation::InvalidateTags`, backed by the strings `save`, `commit`, `delete`, `clear` and `invalidateTags` |
| `TagsInvalidated` | `invalidateTags()` succeeded | `$tags` |
| `ValueComputed` | `get()` called its closure | `$key`, `ValueComputed::$seconds` it took, and `$early` for an early recomputation |

### Performance

The benchmarks compare each pool with its symfony/cache 8.2 counterpart, reading or writing a small array: `MemoryPool` with `ArrayAdapter`, `ApcuPool` with `ApcuAdapter`, `FilesystemPool` with `FilesystemAdapter`, and the tagged read with a `TagAwareAdapter` over an `ArrayAdapter`. Rows that end in "with an expiry" read or write an item that expires in an hour. CI fails a change that makes psr-components take more than 1.10 times Symfony's time on any row except the APCu hit with an expiry, which it reports without gating: `ApcuPool` keeps the exact expiry in each APCu record and checks it against the pool's clock, where `ApcuAdapter` stores the bare value and leaves expiry to APCu. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, Linux on Apple silicon), on 2026-12-20:

| Operation | psr-components | Symfony |
|---|---|---|
| `getItem()` hit in memory | 0.19 μs | 0.23 μs |
| `getItem()` hit in memory, with an expiry | 0.22 μs | 0.25 μs |
| `getItem()` miss and `save()` in memory | 0.79 μs | 1.00 μs |
| `getItem()` miss and `save()` in memory, with an expiry | 0.88 μs | 1.10 μs |
| `Cache::get()` hit in memory | 0.22 μs | 0.33 μs |
| `Cache::get()` hit in memory, with an expiry | 0.32 μs | 0.36 μs |
| `getItem()` hit on a tagged item in memory | 0.43 μs | 0.89 μs |
| `getItem()` hit in APCu | 0.44 μs | 0.47 μs |
| `getItem()` hit in APCu, with an expiry | 0.69 μs | 0.47 μs |
| `getItem()` hit on the filesystem | 3.49 μs | 3.67 μs |

## Testing

`Testing\FakeCache` is a `Cache` on the same core as the real pools, so it validates keys, expires items and invalidates tags exactly as they do. It also records every `save()` and `saveDeferred()`, including those `get()` makes, as a `Cached` record: `Cached::$key`, `Cached::$value` (a copy taken when it was saved), `Cached::$expiresAt` (`null` when the item never expires) and `Cached::$tags`:

```php
use PsrComponents\Cache\Cache;
use PsrComponents\Cache\CacheItem;
use PsrComponents\Cache\Testing\Cached;
use PsrComponents\Cache\Testing\FakeCache;
use PsrComponents\Clock\Testing\FakeClock;

final readonly class TokenProvider
{
    public function __construct(private Cache $cache, private OAuthApi $oauth) {}

    public function token(): string
    {
        return $this->cache->get('oauth.token', function (CacheItem $item): string {
            $token = $this->oauth->requestToken();
            $item->expiresAfter($token->expiresIn - 60);

            return $token->value;
        }, beta: 0);
    }
}

it('requests a token once and again after it expires', function (): void {
    $clock = new FakeClock('2026-01-01 09:00:00');
    $cache = new FakeCache($clock);
    $tokens = new TokenProvider($cache, new StubOAuthApi(expiresIn: 3600));

    $tokens->token();
    $tokens->token();
    $cache->assertCached('oauth.token', times: 1);

    $clock->advance(3540);
    $tokens->token();
    $cache->assertCached('oauth.token', fn (Cached $cached): bool => $cached->value !== '' && $cached->expiresAt !== null, times: 2);
});
```

`FakeCache::assertCached()` passes when the key was saved, with `$match` receiving each `Cached` record for the key and `$times` counting the saves that match. `FakeCache::assertNotCached()` takes the same key and match and passes when no save matches, `FakeCache::assertNothingCached()` when nothing was saved, and `FakeCache::assertInvalidated()` when `invalidateTags()` named the tag, `$times` times if you pass it. Check what the cache holds now through the ordinary PSR-6 methods. `FakeCache::cached()` returns every save in order, `FakeCache::invalidated()` every tag passed to `invalidateTags()`, and `FakeCache::reset()` forgets both, keeping what is cached.

A failed assertion throws `AssertionFailed`, which PHPUnit reports as a failure and counts as an assertion; its message lists every save along with its tags and expiry. An expectation that can never be met, a negative `$times` or a `$match` that returns something other than a bool, throws `InvalidExpectation`; `InvalidExpectation::$expectation` names the argument.

`FakeCache` takes a clock and a `Random\Randomizer`. Pass a `FakeClock` to expire items without waiting, and pass `beta: 0` to `get()`, or a seeded randomizer, to make early recomputation predictable. Every pool and `FakeCache` pass the PSR-6 tests of [cache/integration-tests](https://github.com/php-cache/integration-tests), the PHP Cache project's suite for PSR-6 and PSR-16 implementations, tag tests included. `MemoryPool` and `FakeCache` skip its two tests that read a saved item through a second pool object, because their items live only as long as the object that holds them.

## Errors

| Exception | Extends | Thrown when | Context |
| --- | --- | --- | --- |
| `InvalidKey` | `InvalidArgumentException`, `Psr\Cache\InvalidArgumentException` | a key is empty, holds one of `{}()/\@:`, or isn't a string | `InvalidKey::$key`, `InvalidKey::$reason` |
| `InvalidTag` | `InvalidArgumentException`, `Psr\Cache\InvalidArgumentException` | a tag breaks the same rules | `InvalidTag::$tag`, `InvalidTag::$reason` |
| `ValueNotSerializable` | `InvalidArgumentException`, `Psr\Cache\InvalidArgumentException` | a value holds a closure or a resource | `ValueNotSerializable::$key`, `ValueNotSerializable::$type` |
| `InvalidBeta` | `InvalidArgumentException`, `Psr\Cache\InvalidArgumentException` | `get()` got a negative or NaN `beta` | `InvalidBeta::$beta` |
| `InvalidOption` | `InvalidArgumentException`, `Psr\Cache\InvalidArgumentException` | a pool's `namespace` is invalid, `defaultLifetime` is below 1, `lockTimeout` isn't a positive finite number, or `maxItems` is below 1 | `InvalidOption::$option`, `InvalidOption::$reason` |
| `ApcuUnavailable` | `RuntimeException`, `Psr\Cache\CacheException` | `ApcuPool` was built without a working APCu | `ApcuUnavailable::$extensionLoaded` |
| `UnsafeDirectory` | `RuntimeException`, `Psr\Cache\CacheException` | `FilesystemPool`'s directory could let another user plant entries | `UnsafeDirectory::$directory`, `UnsafeDirectory::$reason` |
| `DirectoryNotWritable` | `RuntimeException`, `Psr\Cache\CacheException` | `FilesystemPool` can't create or write its directory | `DirectoryNotWritable::$directory` |
| `UnsupportedPlatform` | `RuntimeException`, `Psr\Cache\CacheException` | `FilesystemPool` was built on Windows | `UnsupportedPlatform::$os` |
| `PosixUnavailable` | `RuntimeException`, `Psr\Cache\CacheException` | `trustGroup: true` without ext-posix | none |
| `InvalidExpectation` | `InvalidArgumentException` | a `FakeCache` assertion can never be met | `InvalidExpectation::$expectation`: `times` or `match` |
| `AssertionFailed` | `AssertionError` | a `FakeCache` assertion fails | the message lists every save |

The first ten live in `PsrComponents\Cache\Exceptions`; `InvalidExpectation` and `AssertionFailed` live in `PsrComponents\Cache\Testing`. Every message says what to do next. Constructors throw the `CacheException`s, so a misconfigured pool fails at startup, never on a read. The package throws the exceptions in `PsrComponents\Cache\Exceptions` itself, so their constructors are marked `@internal` and aren't part of the public API.

## Next steps

- Read the [PSR-6 specification](https://www.php-fig.org/psr/psr-6/) for the full interface contract.
- Expire items in tests with the `FakeClock` from [psr-components/clock](https://github.com/psr-components/clock), and check cache events with [psr-components/event-dispatcher](https://github.com/psr-components/event-dispatcher).
- Read the [psr-components overview](https://github.com/psr-components/psr-components) for the rest of the suite.
- Read the [changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) for what each release changed.
- Report problems or ask questions in the [monorepo issue tracker](https://github.com/psr-components/psr-components/issues), and report a security vulnerability privately as the [security policy](https://github.com/psr-components/psr-components/security/policy) describes.

---

Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE), at your option.
