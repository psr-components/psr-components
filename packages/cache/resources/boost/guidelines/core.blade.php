@verbatim
## psr-components/cache

**PSR-6 cache pools for PHP 8.5 that compute a missing value once.** `MemoryPool`, `ApcuPool`, and `FilesystemPool` each add a `get()` with stampede protection, tags, and storage failures that read as misses.

### Quickstart

<code-snippet name="Quickstart" lang="php">
use PsrComponents\Cache\CacheItem;
use PsrComponents\Cache\FilesystemPool;

$cache = new FilesystemPool(namespace: 'my-app');

$product = $cache->get('product.42', function (CacheItem $item) use ($api): array {
    $item->expiresAfter(300);

    return $api->product(42);
});
</code-snippet>

On a miss, `get()` calls the closure, saves the result, and returns it. The PSR-6 methods work too, and a write returns `false` when the storage fails.

### Usage

#### Choosing a pool

- `MemoryPool` keeps the 1,000 most recently used items in the process.
- `ApcuPool` shares APCu memory between the host's PHP processes.
- `FilesystemPool` stores files that survive restarts.

<code-snippet name="Choosing a pool" lang="php">
use PsrComponents\Cache\ApcuPool;
use PsrComponents\Cache\FilesystemPool;
use PsrComponents\Cache\MemoryPool;

$cache = new MemoryPool(maxItems: 10_000);
$cache = new ApcuPool(namespace: 'my-app', defaultLifetime: 3600);
$cache = new FilesystemPool(directory: '/var/cache/my-app', namespace: 'my-app');
</code-snippet>

- `FilesystemPool` refuses a directory that another user owns, or that its group or every user can write. `trustGroup: true` accepts a directory shared with a group the process belongs to.
- `FilesystemPool` keeps expired files until the key is saved again. Call `prune()` from a scheduled job to delete them.

#### Tags

`invalidateTags()` makes every item carrying any of the tags a miss.

<code-snippet name="Tags" lang="php">
$cache->save($cache->getItem('product.42')->set($product)->tag('products', 'vendor.7'));

$cache->invalidateTags('vendor.7');
</code-snippet>

#### Stampede protection

On a miss, `get()` lets one caller compute. The others wait up to `lockTimeout` seconds for its result, across processes in `ApcuPool` and `FilesystemPool`. On a hit, `get()` may recompute early as expiry nears, and earlier for a larger `beta`.

<code-snippet name="Stampede protection" lang="php">
$cache = new ApcuPool(lockTimeout: 30.0);

$report = $cache->get('report.daily', $buildReport, beta: 0);
</code-snippet>

### Testing

<code-snippet name="Testing with FakeCache" lang="php">
use PsrComponents\Cache\Testing\Cached;
use PsrComponents\Cache\Testing\FakeCache;
use PsrComponents\Clock\Testing\FakeClock;

$cache = new FakeCache(new FakeClock('2026-01-01 09:00:00'));
$tokens = new TokenProvider($cache);

$tokens->token();
$tokens->token();

$cache->assertCached('oauth.token', fn (Cached $cached): bool => $cached->expiresAt !== null, times: 1);
</code-snippet>

`FakeCache` behaves like the real pools and also has `assertNotCached()`, `assertNothingCached()` and `assertInvalidated()`.

### Best practices

- Type your code against `Psr\Cache\CacheItemPoolInterface` rather than psr-components classes, so any PSR-6 implementation can replace this one.
- In tests, use `PsrComponents\Cache\Testing\FakeCache` instead of a mock, and check what your code did with its `assert*()` methods.
- Catch the specific exceptions in `PsrComponents\Cache\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
