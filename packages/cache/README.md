# psr-components/cache

**PSR-6 cache pools for PHP 8.5 (memory, filesystem, APCu) with tags, stampede protection, and a fake.**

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

## Quickstart

This package is under construction.

## Core concepts

`Cache` extends PSR-6's pool interface with `get()` and `invalidateTags()`. `CacheItem` is its item: `getKey()`, `get()`, `isHit()`, `set()`, `expiresAt()`, `expiresAfter()`, `tag()`, `$item->tags` and `$item->expiration`.

`MemoryPool` keeps items in the process. `ApcuPool` keeps them in APCu shared memory, so every PHP process on the host shares them; it throws `ApcuUnavailable` (see `$extensionLoaded`) when the extension is missing or turned off. With a dispatcher, pools dispatch `CacheHit`, `CacheMiss`, `CacheWritten` `CacheWriteFailed` `TagsInvalidated` (with `$tags`) and `ValueComputed` (with `$duration` and `$early`, after `get()` computes); each carries `$namespace`, plus `$key`, or `$keys` and `$operation` for a failure.

## Testing

Under construction.

## Errors

`InvalidKey` (`$key`, `$reason`), `InvalidTag` (`$tag`, `$reason`), `InvalidBeta` (`$beta`), `InvalidOption` (`$option`, `$reason`) and `ValueNotSerializable` (`$key`, `$type`).

## Next steps

Under construction.
