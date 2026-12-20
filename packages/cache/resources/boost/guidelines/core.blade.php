@verbatim
## psr-components/cache

PSR-6 cache pools for PHP 8.5: in memory, in APCu, and on the filesystem. Every pool adds a `get()` that computes a missing value once however many requests miss it, tag invalidation at a fixed cost, and storage failures that read as misses instead of throwing.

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

`get()` returns the cached value, or calls the closure, saves what it returns, and returns that. The standard PSR-6 methods work too; writes return `false` when the storage fails.

### Usage

#### Choosing a pool

`MemoryPool` keeps the 1,000 most recently used items in the process, `ApcuPool` shares APCu memory between the host's PHP processes, and `FilesystemPool` stores files that survive restarts.

<code-snippet name="Choosing a pool" lang="php">
use PsrComponents\Cache\ApcuPool;
use PsrComponents\Cache\FilesystemPool;
use PsrComponents\Cache\MemoryPool;

$cache = new MemoryPool(maxItems: 10_000);
$cache = new ApcuPool(namespace: 'my-app', defaultLifetime: 3600);
$cache = new FilesystemPool(directory: '/var/cache/my-app', namespace: 'my-app');
</code-snippet>

- Cached values are unserialized when read, so `FilesystemPool` refuses a directory that another user owns or that its group or every user can write. `trustGroup: true` accepts one shared with a group the process belongs to.
- `FilesystemPool` keeps expired files until the key is saved again. Call `prune()` from a scheduled job to delete them.

#### Tags

`invalidateTags()` makes every item carrying any of the tags a miss, at the same cost however many items carry them.

<code-snippet name="Tags" lang="php">
$cache->save($cache->getItem('product.42')->set($product)->tag('products', 'vendor.7'));

$cache->invalidateTags('vendor.7');
</code-snippet>

#### Stampede protection

On a miss, `get()` lets one caller compute while the others wait up to `lockTimeout` seconds for its result, across processes in `ApcuPool` and `FilesystemPool`; on a hit, it may recompute early as expiry nears, earlier for a larger `beta`.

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

`FakeCache` behaves like the real pools and also offers `assertNotCached()`, `assertNothingCached()` and `assertInvalidated()`.

### Best practices

- Type your code against `Psr\Cache\CacheItemPoolInterface` rather than psr-components classes, so any PSR-6 implementation can replace this one.
- In tests, use `PsrComponents\Cache\Testing\FakeCache` instead of a mock, and check what your code did with its `assert*()` methods.
- Catch the specific exceptions in `PsrComponents\Cache\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
