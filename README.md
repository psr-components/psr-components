# psr-components

[![Coverage](https://raw.githubusercontent.com/psr-components/psr-components/coverlint/coverage.svg)](https://github.com/psr-components/psr-components/blob/coverlint/README.md)

Fast, strictly typed PSR implementations for modern PHP, an async runtime with structured concurrency, and a non-blocking DNS resolver. The thirteen packages work with `new` and no setup. The PSR implementations meet only at PSR interfaces, so you can mix them with any other implementation; the async runtime implements no PSR, takes any PSR-20 clock and PSR-3 logger, and builds on `psr-components/clock`.

## Installation

```bash
composer require psr-components/all
```

Or install one package, such as `composer require psr-components/http-client`. Requires PHP 8.5 and Composer 2.

## Packages

| Package                                                        | PSR    | Highlights                                                         |
| -------------------------------------------------------------- | ------ | ------------------------------------------------------------------ |
| [`psr-components/all`](packages/all)                           | all    | every package below in one install                                 |
| [`psr-components/async`](packages/async)                       | -      | a Fiber runtime with structured concurrency                        |
| [`psr-components/cache`](packages/cache)                       | PSR-6  | memory, filesystem, and APCu pools with tags                       |
| [`psr-components/clock`](packages/clock)                       | PSR-20 | a system clock and a fake for tests                                |
| [`psr-components/container`](packages/container)               | PSR-11 | autowiring, scopes, and lazy services                              |
| [`psr-components/dns`](packages/dns)                           | -      | a non-blocking DNS resolver that asks the system's own service     |
| [`psr-components/event-dispatcher`](packages/event-dispatcher) | PSR-14 | typed and attribute listeners with priorities                      |
| [`psr-components/http-client`](packages/http-client)           | PSR-18 | HTTP/1.1, HTTP/2 and opt-in HTTP/3 on native sockets, with retries |
| [`psr-components/http-factory`](packages/http-factory)         | PSR-17 | all six factories in one class                                     |
| [`psr-components/http-handlers`](packages/http-handlers)       | PSR-15 | a lazy middleware pipeline and a response emitter                  |
| [`psr-components/http-message`](packages/http-message)         | PSR-7  | strictly validated, immutable messages                             |
| [`psr-components/link`](packages/link)                         | PSR-13 | a `Link` header parser and writer                                  |
| [`psr-components/log`](packages/log)                           | PSR-3  | line and JSON output                                               |
| [`psr-components/simple-cache`](packages/simple-cache)         | PSR-16 | a simple cache over any PSR-6 pool                                 |

The optional PHP extension [`psr-components/ext-http`](extensions/http), installed with PIE, runs `http-client`'s HTTP/3 transport in C.

## Principles

- **True to the PSRs.** PSR methods behave exactly as the standard says, including the exceptions they throw. Extras sit beside the PSR surface.
- **Zero configuration.** `new Client()`, `new Logger()` and `new SystemClock()` work as they are, and options are named arguments.
- **Built for tests.** Packages that do I/O or keep state ship fakes under `Testing`, and everything that reads time uses PSR-20, so one `FakeClock` makes retries and expiry instant to test.

See also [benchmarks](docs/benchmarks.md), the [changelog](CHANGELOG.md), the [versioning policy](VERSIONING.md), the [security policy](SECURITY.md), and [`llms.txt`](llms.txt) and [`llms-full.txt`](llms-full.txt) for coding agents. Laravel Boost picks up guidelines from each package that a Laravel app requires directly.

## Contributing

Changes land in this repository, since the per-package repositories are read-only; see [CONTRIBUTING.md](CONTRIBUTING.md).

## License

Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE), at your option.
