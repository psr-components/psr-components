# psr-components/cache

PSR-6 cache pools for PHP 8.5: in memory, in APCu, and on the filesystem. Every pool adds a `get()` that computes a missing value once however many requests miss it, tag invalidation at a fixed cost, and storage failures that read as misses instead of throwing. Each pool is faster than its symfony/cache counterpart on every benchmark except an APCu hit on an item with an expiry ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#cache)).

## Installation

```bash
composer require psr-components/cache
```

`ApcuPool` needs ext-apcu, and `FilesystemPool` with `trustGroup: true` needs ext-posix.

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

`get()` returns the cached value, or calls the closure, saves what it returns, and returns that. The standard PSR-6 methods work too; writes return `false` when the storage fails.

## Usage

### Choosing a pool

`MemoryPool` keeps the 1,000 most recently used items in the process, `ApcuPool` shares APCu memory between the host's PHP processes, and `FilesystemPool` stores files that survive restarts.

```php
use PsrComponents\Cache\ApcuPool;
use PsrComponents\Cache\FilesystemPool;
use PsrComponents\Cache\MemoryPool;

$cache = new MemoryPool(maxItems: 10_000);
$cache = new ApcuPool(namespace: 'my-app', defaultLifetime: 3600);
$cache = new FilesystemPool(directory: '/var/cache/my-app', namespace: 'my-app');
```

- Cached values are unserialized when read, so `FilesystemPool` refuses a directory that another user owns or that its group or every user can write. `trustGroup: true` accepts one shared with a group the process belongs to.
- `FilesystemPool` keeps expired files until the key is saved again. Call `prune()` from a scheduled job to delete them.

### Tags

`invalidateTags()` makes every item carrying any of the tags a miss, at the same cost however many items carry them.

```php
$cache->save($cache->getItem('product.42')->set($product)->tag('products', 'vendor.7'));

$cache->invalidateTags('vendor.7');
```

### Stampede protection

On a miss, `get()` lets one caller compute while the others wait up to `lockTimeout` seconds for its result, across processes in `ApcuPool` and `FilesystemPool`; on a hit, it may recompute early as expiry nears, earlier for a larger `beta`.

```php
$cache = new ApcuPool(lockTimeout: 30.0);

$report = $cache->get('report.daily', $buildReport, beta: 0);
```

## Testing

```php
use PsrComponents\Cache\Testing\Cached;
use PsrComponents\Cache\Testing\FakeCache;
use PsrComponents\Clock\Testing\FakeClock;

$cache = new FakeCache(new FakeClock('2026-01-01 09:00:00'));
$tokens = new TokenProvider($cache);

$tokens->token();
$tokens->token();

$cache->assertCached('oauth.token', fn (Cached $cached): bool => $cached->expiresAt !== null, times: 1);
```

`FakeCache` behaves like the real pools and also offers `assertNotCached()`, `assertNothingCached()` and `assertInvalidated()`.

## Errors

| Exception              | Thrown when                                                          |
| ---------------------- | -------------------------------------------------------------------- |
| `InvalidKey`           | a key is empty or contains one of `{}()/\@:`                         |
| `InvalidTag`           | a tag breaks the same rules                                          |
| `ValueNotSerializable` | a value holds a closure or a resource                                |
| `InvalidBeta`          | `get()` gets a negative or NaN `beta`                                |
| `InvalidOption`        | a pool option such as `namespace` or `maxItems` is invalid           |
| `ApcuUnavailable`      | APCu isn't loaded or enabled (the CLI also needs `apc.enable_cli=1`) |
| `UnsafeDirectory`      | another user could plant entries in `FilesystemPool`'s directory     |
| `DirectoryNotWritable` | `FilesystemPool` can't create or write its directory                 |
| `UnsupportedPlatform`  | `FilesystemPool` is built on Windows                                 |
| `PosixUnavailable`     | `trustGroup: true` is passed without ext-posix                       |

The first five extend `InvalidArgumentException` and implement `Psr\Cache\InvalidArgumentException`. The rest extend `RuntimeException`, implement `Psr\Cache\CacheException`, and come only from constructors, so a misconfigured pool fails at startup.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/cache/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
