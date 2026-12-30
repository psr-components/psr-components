# psr-components/all

Every psr-components package in one install: implementations of eleven PSRs for PHP 8.5, an async runtime, and a non-blocking DNS resolver. The PSR implementations meet only at PSR interfaces, so you can swap any of them for another implementation. The async runtime implements no PSR: it takes any PSR-20 clock and PSR-3 logger, and builds on `psr-components/clock`. All of them release together at one version.

## Installation

```bash
composer require psr-components/all
```

This installs every package below from the same release. It's meant for applications: a library should require only the packages it uses, or only the `psr/*` interfaces.

| Package                                                                                 | PSR    | Highlights                                                         |
| --------------------------------------------------------------------------------------- | ------ | ------------------------------------------------------------------ |
| [`psr-components/async`](https://github.com/psr-components/async)                       | none   | a Fiber runtime with structured concurrency                        |
| [`psr-components/cache`](https://github.com/psr-components/cache)                       | PSR-6  | memory, filesystem, and APCu pools with tags                       |
| [`psr-components/clock`](https://github.com/psr-components/clock)                       | PSR-20 | a system clock and a fake for tests                                |
| [`psr-components/container`](https://github.com/psr-components/container)               | PSR-11 | autowiring, scopes, and lazy services                              |
| [`psr-components/dns`](https://github.com/psr-components/dns)                           | none   | a non-blocking DNS resolver that asks the system's own service     |
| [`psr-components/event-dispatcher`](https://github.com/psr-components/event-dispatcher) | PSR-14 | typed and attribute listeners with priorities                      |
| [`psr-components/http-client`](https://github.com/psr-components/http-client)           | PSR-18 | HTTP/1.1, HTTP/2 and opt-in HTTP/3 on native sockets, with retries |
| [`psr-components/http-factory`](https://github.com/psr-components/http-factory)         | PSR-17 | all six factories in one class                                     |
| [`psr-components/http-handlers`](https://github.com/psr-components/http-handlers)       | PSR-15 | a lazy middleware pipeline and a response emitter                  |
| [`psr-components/http-message`](https://github.com/psr-components/http-message)         | PSR-7  | strictly validated, immutable messages                             |
| [`psr-components/link`](https://github.com/psr-components/link)                         | PSR-13 | a `Link` header parser and writer                                  |
| [`psr-components/log`](https://github.com/psr-components/log)                           | PSR-3  | line and JSON output                                               |
| [`psr-components/simple-cache`](https://github.com/psr-components/simple-cache)         | PSR-16 | a simple cache over any PSR-6 pool                                 |

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
