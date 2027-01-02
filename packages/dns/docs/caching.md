# Caching

The package's own client keeps its answers in memory and, when you pass `cache`, in a PSR-16 cache that processes share. The package never caches the hosts file or names answered by rule, such as `localhost`. It never caches the answers of a system service, which keeps its own cache.

## How long an answer is kept

| Answer                                                  | Kept for                                                                                                                        |
| ------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------- |
| Records                                                 | the smallest TTL among them and the aliases that led to them, at most 86,400 seconds                                            |
| No such name, or nothing of that type                   | the smaller of the SOA record's TTL and its minimum field, at most 3,600 seconds; not kept when the reply has no SOA (RFC 2308) |
| Every server failed (`LookupFailed`)                    | 5 seconds, in memory only                                                                                                       |
| Every try found its server unreachable (`LookupFailed`) | not kept                                                                                                                        |
| Every server stayed silent (`LookupTimedOut`)           | 1 second, in memory only                                                                                                        |

- A TTL of 0 is not kept, and a TTL with its top bit set counts as 0 (RFC 2181).
- The resolver never serves an answer past its TTL.
- The resolver throws a kept failure again, the same exception, until its time has passed.
- The resolver's PSR-20 clock measures these times: see [Timeouts and clocks](system.md#timeouts-and-clocks).

## In memory

Each resolver keeps up to 4,096 questions in about 32 MiB at most, and drops the least recently used first. A question is a name and a type, and names compare without regard to letter case. An answer over 4 MiB is returned but not kept in memory, and a shared cache still gets it. An event for an answer from memory carries `Source::Cache`. [What `ttl` means](records.md#what-ttl-means) gives the `ttl` of a cached record.

## The shared cache

```php
use PsrComponents\Cache\ApcuPool;
use PsrComponents\Dns\Resolver;
use PsrComponents\SimpleCache\SimpleCache;

$dns = new Resolver(servers: ['192.0.2.53'], cache: new SimpleCache(new ApcuPool('dns')));

$addresses = $dns->resolve('example.com');
```

Pass a PSR-16 cache as `cache` to `new Resolver()` or `Resolver::system()`. The resolver reads it when memory has nothing, and writes each answer to it with the answer's lifetime as the PSR-16 TTL. Under PHP-FPM, it carries answers from one request to the next. A PSR-16 call blocks the process, so use a cache in shared memory, such as APCu.

Whoever can write these entries chooses what the resolver answers, for up to a day. Give the resolver a cache that only the app writes.

The key is `dns.` followed by 40 hex characters of SHA-256 over the servers in force and the question. The value is an array of `v` (the version of its shape, `1`), `servers` (the SHA-256 of the servers in force), `name`, `type`, `at` and `expires` (Unix times), `exists`, and `records`. Each record is `[name, type, ttl, data]`, with `data` in base64.

The resolver uses a value only when it has this shape and version and names the same servers and question. The value must not have expired, must expire within a day, and must hold records of the type asked that the resolver can read. Anything else is a miss.

A `CacheException` is a miss on reading. On writing, the resolver ignores it and still keeps the answer in memory.

### Exceptions from your own code

An exception that the PSR-16 cache, the logger or a listener throws, other than a `CacheException`, passes through the resolver unchanged. When several tasks wait for the same question, the call of the task that asked first throws it, after every waiting task has its answer.

## Scope

Answers are kept for the servers in force, in any order: the same name asked of other servers is another question. When the servers change, such as when `resolv.conf` gets other `nameserver` lines, the resolver empties the memory cache. It no longer reads the shared entries of the old servers. A change of another setting, such as the search list or `ndots`, keeps the memory cache.
