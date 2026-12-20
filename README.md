# psr-components

**Lightning-fast PSR implementations for modern PHP applications. Compatible, strictly typed, and built for scalability and testability.**

psr-components is a suite of implementations of eleven PHP-FIG standards, designed as one system. Each package does exactly what its PSR says, works with `new` and no setup, and ships the fakes you need to test code that depends on it. Packages connect to each other only through PSR interfaces, so you can mix them with any other implementation.

The suite is built for library and SDK authors first: packages small enough to require directly, with no runtime dependencies beyond the `psr/*` interfaces.

## Installation

Install every package at once:

```bash
composer require psr-components/all
```

Or install only the packages you use, such as the HTTP client:

```bash
composer require psr-components/http-client
```

A library or SDK should require only the packages it uses, or only the `psr/*` interfaces, so its users can pick any implementation.

## Packages

| Package | PSR |
|---|---|
| [`psr-components/all`](packages/all) | Every package in this table, in one install |
| [`psr-components/cache`](packages/cache) | PSR-6 Cache (memory, filesystem, and APCu pools with tags and stampede protection) |
| [`psr-components/clock`](packages/clock) | PSR-20 Clock |
| [`psr-components/container`](packages/container) | PSR-11 Container (autowiring, scopes, lazy services, and a deploy-time plan file) |
| [`psr-components/event-dispatcher`](packages/event-dispatcher) | PSR-14 Event dispatcher |
| [`psr-components/http-client`](packages/http-client) | PSR-18 HTTP client (HTTP/1.1 and HTTP/2 over native sockets, with retries, a circuit breaker and concurrent sending) |
| [`psr-components/http-factory`](packages/http-factory) | PSR-17 HTTP factories |
| [`psr-components/http-handlers`](packages/http-handlers) | PSR-15 HTTP handlers and middleware (a lazy pipeline, a response emitter, and a fake handler) |
| [`psr-components/http-message`](packages/http-message) | PSR-7 HTTP messages |
| [`psr-components/link`](packages/link) | PSR-13 Links (a forgiving `Link` header parser and a writer that always round-trips) |
| [`psr-components/log`](packages/log) | PSR-3 Logger |
| [`psr-components/simple-cache`](packages/simple-cache) | PSR-16 Simple cache (over any PSR-6 pool, with a fake) |

Every package releases together at one version number, and the [changelog](CHANGELOG.md) lists what each release changed. [VERSIONING.md](VERSIONING.md) explains what each release promises, and [SECURITY.md](SECURITY.md) explains how to report a vulnerability.

Coding assistants and other tools can read [`llms.txt`](llms.txt) for an index of the suite, or [`llms-full.txt`](llms-full.txt) for every package README in one file.

## Principles

- **True to the PSRs.** PSR methods behave exactly as the standard says, including the exceptions they throw. Extras sit beside the PSR surface, never in place of it.
- **Zero configuration.** `new Client()`, `new Logger()` and `new SystemClock()` do something sensible. Named arguments, never option arrays.
- **Fakes included.** Every package with behaviour worth faking ships fakes under a `Testing` namespace, with the same assertion style across the suite (`assertSlept`, `assertSent`, `assertLogged`, …) and failure messages that show what actually happened.
- **Deterministic time.** Everything that reads or waits on time does it through PSR-20, so one `FakeClock` makes retries, TTLs, and backoff instant to test.
- **Modern, strict PHP.** PHP 8.5, immutable value objects, enums, native types everywhere, PHPStan at max level, and Psalm at level 1.

## Requirements

- PHP 8.5 or newer
- Composer 2

## Contributing

All development happens in this repository; the per-package repositories are read-only. See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE), at your option.
