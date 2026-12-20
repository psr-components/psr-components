# Versioning

psr-components follows [Semantic Versioning 2.0.0](https://semver.org/spec/v2.0.0.html) from 1.0.0 onward. Before 1.0, a minor release (0.10 to 0.11) may break anything.

## One version for the whole suite

Every package releases together with one version number, including packages with no changes. A breaking change in any package makes the next release a major release for all of them.

Packages require each other at the current minor version or later (`^1.4` in a 1.4 release). `psr-components/all` requires every package at exactly the current minor version (`~1.4.0`), so installing it at a version installs the packages that were tested together.

## What 1.x promises

Within a major version, upgrading never breaks code that uses the public API as documented. The public API is:

- every class, interface, enum, method, property and constant outside a namespace named `Internal` and not marked `@internal`, including the fakes under `Testing`;
- parameter names, since every package is meant to be called with named arguments;
- the properties of events and exceptions, the exception class names, and the PSR exception interfaces each one implements;
- log context keys and event properties.

## What it doesn't promise

- **Internal code.** Anything in an `Internal` namespace or marked `@internal` can change in any release. Exception constructors are marked `@internal` unless the package's README shows you constructing that exception.
- **Messages.** The wording of exception messages and log message templates can change in any release. Assert on exception classes, their properties, and log context instead.
- **New enum cases.** An enum can gain cases in a minor release. Give a `match` over one of the suite's enums a `default` arm.
- **New methods on `PsrComponents\Cache\Cache`.** Only this suite implements it, so it can gain methods in a minor release. To write your own pool, implement `Psr\Cache\CacheItemPoolInterface`. Interfaces you're meant to implement, such as `PsrComponents\Clock\SleepingClock` and `PsrComponents\Clock\Scheduler`, gain methods only in a major release.
- **Defaults for limits and timeouts.** A minor release can change a default limit or timeout, for example to make it safer. Pass the value explicitly to keep it.
- **Serialized data.** A serialized object unserializes only with the same major version.
- **Behaviour that contradicts a PSR or an RFC.** Fixing it isn't a breaking change.

## PHP and PSR versions

Each release supports the PHP versions that CI tests, currently 8.5 and 8.6. A minor release can raise the minimum PHP version; Composer then keeps older PHP versions on the last release that supports them. A patch release never does.

Each package supports only the latest major version of its `psr/*` interfaces. Moving to a new major version of one is a major release of the suite.

## Deprecations

Before a major release removes or renames something, a minor release marks it `#[\Deprecated]`, names the replacement in the attribute and in `CHANGELOG.md`, and `UPGRADE.md` explains the change.

## Fixes

Bug and security fixes go into the latest minor version. See [SECURITY.md](SECURITY.md) to report a vulnerability.
