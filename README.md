# psr-components

[![Coverage](https://raw.githubusercontent.com/psr-components/psr-components/coverlint/coverage.svg)](https://github.com/psr-components/psr-components/blob/coverlint/README.md)

**Eleven PSRs, an async runtime, and a DNS resolver for PHP 8.5.** Each is one Composer package that works with `new` and requires only PHP, `psr/*` interfaces, and its siblings. The PSR implementations meet only at PSR interfaces, so you can adopt one package and keep the rest of your stack.

- **Fast, and held to it.** CI benchmarks each package against the most widely used implementations of its PSR. It fails a change that takes more than 1.10 times the fastest competitor's time on a gated row ([benchmarks](docs/benchmarks.md)).
- **HTTP/3 without ext-curl.** [`http-client`](packages/http-client/README.md) speaks HTTP/1.1, HTTP/2, and HTTP/3 on native sockets. A GET on an open connection takes 22 μs, against 45 μs for Guzzle and 54 μs for Symfony HttpClient.
- **Structured concurrency without an extension.** In [`async`](packages/async/README.md), a scope returns only when every task in it has finished. A failure, a cancellation, or a timeout unwinds them all.
- **Tests without mocks.** Packages that do I/O or keep state ship fakes under `Testing`. Everything that reads time takes a PSR-20 clock, so one `FakeClock` makes retries, expiry, and timeouts instant to test.
- **True to the PSRs.** PSR methods behave as the standard says, exceptions included. Extras sit beside the PSR surface.
- **Checked on every change.** CI requires 100% test coverage, PHPStan at its maximum level with strict rules, and Psalm at level 1. It also runs 16 fuzz targets.
- **Ready for coding agents.** [`llms.txt`](llms.txt) and [`llms-full.txt`](llms-full.txt) describe every package. Laravel Boost reads the guidelines of each package that a Laravel app requires.

## Installation

```bash
composer require psr-components/all
```

Or install one package, such as `composer require psr-components/http-client`. Requires PHP 8.5 or later and Composer 2. Before 1.0, a minor release may break the API: see the [versioning policy](VERSIONING.md).

## Quickstart

```php
use PsrComponents\Async\Scope;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Factory\HttpFactory;

$client = new Client();
$factory = new HttpFactory();

[$com, $org] = Scope::all([
    fn() => $client->sendRequest($factory->createRequest('GET', 'https://example.com/')),
    fn() => $client->sendRequest($factory->createRequest('GET', 'https://example.org/')),
]);

echo $com->getStatusCode(), ' ', $org->getStatusCode(), "\n";
```

Both requests are on the wire at once, and the code still reads top to bottom. `Client` is a PSR-18 client and `HttpFactory` is a PSR-17 factory, so both work with any library that takes those interfaces.

### Test it with no network and no wait

```php
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Response;

$fake = new FakeClient();
$fake->respond('GET https://api.example.com/*', [new Response(429, ['Retry-After' => '30']), new Response(200)]);
$clock = new FakeClock();

$client = Client::resilient($fake, clock: $clock);
$client->sendRequest(new HttpFactory()->createRequest('GET', 'https://api.example.com/users/42'));

$fake->assertSent('GET https://api.example.com/*', times: 2);
$clock->assertSlept(30);
```

`FakeClient` plays the two responses in order. The retry waits the 30 seconds the server asked for on the `FakeClock`, so the test takes no real time.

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

The optional PHP extension [`psr-components/ext-http`](extensions/http) runs the HTTP/3 transport of `http-client` in C. Install it with PIE.

## More

- [Benchmarks](docs/benchmarks.md): every comparison, and which ones CI gates
- [Changelog](CHANGELOG.md) and [upgrade guide](UPGRADE.md)
- [Versioning policy](VERSIONING.md) and [security policy](SECURITY.md)

## Contributing

The per-package repositories are read-only. Send changes to this repository: see [CONTRIBUTING.md](CONTRIBUTING.md).

## License

Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE), at your option.
