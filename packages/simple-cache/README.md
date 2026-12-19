# psr-components/simple-cache

A [PSR-16](https://www.php-fig.org/psr/psr-16/) simple cache for PHP 8.5 over any PSR-6 pool.

## Installation

```bash
composer require psr-components/simple-cache
```

## Quickstart

```php
use PsrComponents\SimpleCache\SimpleCache;

$cache = new SimpleCache();
$cache->set('greeting', 'hello', 60);
$cache->get('greeting');
```

## Core concepts

`SimpleCache` implements PSR-16 over any PSR-6 pool: `SimpleCache::get()`, `SimpleCache::set()`, `SimpleCache::delete()`, `SimpleCache::has()`, `SimpleCache::clear()`, `SimpleCache::getMultiple()`, `SimpleCache::setMultiple()` and `SimpleCache::deleteMultiple()`.

## Testing

`FakeSimpleCache` records writes, deletes and clears: `FakeSimpleCache::written()` returns `Written` records with `$key`, `$value` and `$expiresAt`, and `FakeSimpleCache::reset()` forgets them. `FakeSimpleCache::assertWritten()`, `FakeSimpleCache::assertNotWritten()`, `FakeSimpleCache::assertNothingWritten()`, `FakeSimpleCache::assertDeleted()` and `FakeSimpleCache::assertCleared()` throw `AssertionFailed` on failure, and `InvalidExpectation` (with `$times` or `$returned`) for an impossible expectation.

## Errors

| Exception | Thrown when |
|---|---|
| `InvalidKey` | a key is empty or contains a reserved character; `$key` and `$reason` say which |
| `ValueNotSerializable` | a value can't be serialized; `$key` and `$type` say which |

## Next steps

- [psr-components/cache](https://github.com/psr-components/cache)
