# Caching

The package's own client keeps the answers it gets, in memory and, when `cache` is given, in a PSR-16 cache that other processes share. What a system service answers is never cached by the package, since the service keeps a cache of its own and knows when the network changes, and neither are the hosts file and the names answered by rule, such as `localhost`. This page covers how long each answer is kept, the memory cache, the shared cache's key and value, what is never shared, and how the cache follows a change of servers.

## How long an answer is kept

| Answer                                                           | Kept for                                                                                                                              |
| ---------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------- |
| Records                                                          | the smallest TTL among them and the aliases that led to them, at most 86,400 seconds                                                  |
| No such name, or nothing of that type                            | the smaller of the SOA record's TTL and its minimum field, at most 3,600 seconds, and not at all when the reply has no SOA (RFC 2308) |
| Every server failed (`LookupFailed`)                             | 5 seconds, in memory only                                                                                                             |
| Every try found its server could not be reached (`LookupFailed`) | not at all                                                                                                                            |
| Every server stayed silent (`LookupTimedOut`)                    | 1 second, in memory only                                                                                                              |

A TTL of 0 is not kept, and a TTL with its top bit set counts as 0 (RFC 2181). A remembered failure is thrown again, the same exception, until its seconds have passed. Time is the resolver's PSR-20 clock, the `clock` argument and the system's otherwise, so a test that hands the resolver a `FakeClock` and advances it sees an answer expire with no real wait. An answer is never served past its TTL.

## In memory

Each resolver keeps up to 4,096 questions, a name and a type each, with the name compared without regard to letter case, in no more than about 32 MiB, and drops the least recently used first. An answer that would take more than 4 MiB of that alone, such as one of a few thousand records, is returned and not kept in memory, and a shared cache still gets it. A record served from memory has the `ttl` that is left of it, and no more than its answer has left, and an event for it carries `Source::Cache`.

## The shared cache

```php
use PsrComponents\Cache\ApcuPool;
use PsrComponents\Dns\Resolver;
use PsrComponents\SimpleCache\SimpleCache;

$dns = new Resolver(servers: ['192.0.2.53'], cache: new SimpleCache(new ApcuPool('dns')));

$addresses = $dns->resolve('example.com');
```

A PSR-16 cache given as `cache`, to `new Resolver()` or `Resolver::system()`, is read when memory has nothing and written with each answer, with its lifetime as the PSR-16 TTL. It is what lets an app that starts afresh for each request, under PHP-FPM, keep answers from one request to the next. A PSR-16 call blocks the process, so use a cache in shared memory, such as APCu.

The key is `dns.` followed by 40 hex characters of SHA-256 over the servers in force and the question, so a name's bytes never meet the characters PSR-16 reserves. The value is an array:

| Field     | Holds                                                                                          |
| --------- | ---------------------------------------------------------------------------------------------- |
| `v`       | `1`, the version of this shape                                                                 |
| `servers` | the SHA-256, in hex, of the servers in force                                                   |
| `name`    | the name asked, in lower case                                                                  |
| `type`    | the type asked                                                                                 |
| `at`      | the Unix time, in seconds, at which it was written                                             |
| `expires` | the Unix time at which it expires                                                              |
| `exists`  | whether the name exists: `true`, `false` or `null`                                             |
| `records` | a list of `[name, type, ttl, data]`, each record as it was when written, with `data` in base64 |

A value read back counts only when it is of that shape and version, names the same servers and the same question, expires within a day and has not expired, and has records that read, each owned by a name written as a reply gives it and of the type asked (any type for `Type::Any`), and no more of them than one reply of 65,535 bytes can carry; anything else is a miss. A hit's TTLs count from the second in `at`, so a record written with 300 seconds and read 100 seconds later has 200, no record has more than is left before `expires`, and it is copied into memory until `expires` or its shortest record runs out, whichever comes first, so a value written by a clock ahead of the resolver's never gives a record a TTL below 1. A `CacheException` from the cache is a miss on reading and is ignored on writing, where the answer is still kept in memory.

**Never shared:** failures and timeouts, which stay in memory for their 5 seconds and 1 second, or not at all when every try found its server could not be reached, and everything a system service answers, which is not cached at all.

Whoever can write an entry under these keys chooses what the resolver answers, for up to a day, so give it a cache only the app writes.

### Exceptions from your own code

An exception that the PSR-16 cache, the logger or a listener throws, other than a `CacheException`, comes from the caller's own code and is not one of the resolver's. When several tasks wait for the same question, the task that asked first sends it, and that task's call throws the exception, after every task waiting with it has its answer.

## Scope

Answers are kept for the servers in force: the same name asked of other servers is another question, and the order of the servers does not matter. When the servers in force change, as when `resolv.conf` is rewritten with other `nameserver` lines, the memory cache is emptied and the shared entries written for the old servers are no longer read. A change of any other setting, such as the search list or `ndots`, keeps what memory holds.
