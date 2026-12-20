# psr-components/all

**Every psr-components package in one install: implementations of eleven PSRs for PHP 8.5, built to work together.**

This metapackage holds no code of its own. It requires the eleven packages below, which meet only at PSR interfaces, so they work together and with anything else that speaks the same interfaces.

It's part of [psr-components](https://github.com/psr-components/psr-components), a suite of lightning-fast PSR implementations for modern PHP applications.

- [Installation](#installation)
- [Quickstart](#quickstart)
- [Core concepts](#core-concepts)
- [Testing](#testing)
- [Errors](#errors)
- [Next steps](#next-steps)

## Installation

```bash
composer require psr-components/all
```

This installs every package below at the same minor version. Requires PHP 8.5.

| Package | PSR |
| --- | --- |
| [`psr-components/cache`](https://github.com/psr-components/cache) | PSR-6 Cache |
| [`psr-components/clock`](https://github.com/psr-components/clock) | PSR-20 Clock |
| [`psr-components/container`](https://github.com/psr-components/container) | PSR-11 Container |
| [`psr-components/event-dispatcher`](https://github.com/psr-components/event-dispatcher) | PSR-14 Event dispatcher |
| [`psr-components/http-client`](https://github.com/psr-components/http-client) | PSR-18 HTTP client |
| [`psr-components/http-factory`](https://github.com/psr-components/http-factory) | PSR-17 HTTP factories |
| [`psr-components/http-handlers`](https://github.com/psr-components/http-handlers) | PSR-15 HTTP handlers and middleware |
| [`psr-components/http-message`](https://github.com/psr-components/http-message) | PSR-7 HTTP messages |
| [`psr-components/link`](https://github.com/psr-components/link) | PSR-13 Links |
| [`psr-components/log`](https://github.com/psr-components/log) | PSR-3 Logger |
| [`psr-components/simple-cache`](https://github.com/psr-components/simple-cache) | PSR-16 Simple cache |

`psr-components/all` is for applications. A library or SDK should require only the packages it uses, or better, only the `psr/*` interfaces, so its users can pick any implementation.

## Quickstart

Bind the PSR interfaces once in the container, and every class that asks for one gets the suite's implementation:

```php
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use PsrComponents\Cache\FilesystemPool;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Container\Container;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Handlers\Emitter;
use PsrComponents\Http\Handlers\Pipeline;
use PsrComponents\Http\Message\ServerRequest;
use PsrComponents\Log\Logger;
use PsrComponents\SimpleCache\SimpleCache;

$container = new Container([
    ClockInterface::class => new SystemClock(),
    LoggerInterface::class => fn (ContainerInterface $c): LoggerInterface => new Logger(clock: $c->get(ClockInterface::class)),
    CacheItemPoolInterface::class => fn (ContainerInterface $c): CacheItemPoolInterface => new FilesystemPool(
        namespace: 'my-app',
        clock: $c->get(ClockInterface::class),
    ),
    CacheInterface::class => fn (ContainerInterface $c): CacheInterface => new SimpleCache($c->get(CacheItemPoolInterface::class)),
    ClientInterface::class => fn (ContainerInterface $c): ClientInterface => Client::resilient(
        clock: $c->get(ClockInterface::class),
        logger: $c->get(LoggerInterface::class),
    ),
]);

$app = new Pipeline([ErrorPages::class, StartSession::class, Router::class], fallback: new NotFoundPage(), container: $container);

new Emitter()->emit($app->handle(ServerRequest::fromGlobals()));
```

`ErrorPages`, `StartSession`, `Router` and `NotFoundPage` are your own middleware and handler. The container builds each one the first time a request reaches it, and passes the clock, logger, caches and HTTP client to any constructor that asks for them. The client retries what is safe to retry, waits through the same clock, and logs each attempt.

## Core concepts

### Packages meet at PSR interfaces

No package's public API names another package's classes. The HTTP client takes any PSR-17 factory, the cache takes any PSR-20 clock and PSR-14 dispatcher, the pipeline takes any PSR-11 container. So you can swap one package for another implementation, such as Monolog for the logger, and the rest keep working.

### Defaults that work with no configuration

The main classes work with `new` and no arguments: `new Client()`, `new Logger()`, `new SimpleCache()`, `new Container()`. Optional collaborators, such as a logger or an event dispatcher, default to doing nothing, and the clock defaults to the system clock, so you pass only what you want to change.

### One clock for everything that waits or expires

Cache lifetimes, retry backoff, circuit breaker timeouts and log timestamps all read time through PSR-20. Pass the same clock to each, and in tests one `FakeClock` moves them all forward together, with no real waiting.

### One version

Every package releases together with one version number, and `psr-components/all` requires each one at its own minor version, so Composer installs packages from one release line that was tested together.

## Testing

Each package that does I/O or keeps state ships a fake under its `Testing` namespace. A fake implements the same PSR interface, runs the same conformance tests as the real class, and has assertions that PHPUnit and Pest report as failures:

| Fake | Package | Replaces |
| --- | --- | --- |
| `FakeCache` | cache | a PSR-6 pool |
| `FakeClient` | http-client | a PSR-18 client |
| `FakeClock` | clock | a PSR-20 clock |
| `FakeContainer` | container | a PSR-11 container |
| `FakeEventDispatcher` | event-dispatcher | a PSR-14 dispatcher |
| `FakeHandler` | http-handlers | a PSR-15 request handler |
| `FakeLogger` | log | a PSR-3 logger |
| `FakeSimpleCache` | simple-cache | a PSR-16 cache |

The fakes work together. Here, a retry is tested without a network and without waiting, and the events show the client scheduled one retry and waited before making it:

```php
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Events\RetryScheduled;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;

$clock = new FakeClock();
$events = new FakeEventDispatcher();
$server = new FakeClient();
$server->respond('GET https://api.example.com/*', [new Response(503), new Response(200)]);

$client = Client::resilient($server, clock: $clock, dispatcher: $events);
$client->sendRequest(new Request('GET', 'https://api.example.com/users/42'));

$server->assertSent('GET https://api.example.com/*', times: 2);
$events->assertDispatched(RetryScheduled::class, fn (RetryScheduled $retry): bool => $retry->attempt === 2 && $retry->delay > 0, times: 1);
$clock->assertSlept();
```

The test asserts on `RetryScheduled::$attempt`, an event property, rather than on the retry's log message, because event properties and log context keys stay stable within a major version and message wording doesn't; see [VERSIONING.md](https://github.com/psr-components/psr-components/blob/main/VERSIONING.md).

## Errors

Each package throws its own exceptions from its `Exceptions` namespace, such as `PsrComponents\Http\Client\Exceptions\NetworkError` or `PsrComponents\Container\Exceptions\NotFound`. Where the PSR defines exception interfaces, each one implements the right one. An exception with details to share carries them as typed `readonly` properties, and every message says what to do next. Catch the PSR interface in code that should work with any implementation, and the class when you need its details.

Each package lists its exceptions under Errors in its README: [cache](https://github.com/psr-components/cache#errors), [clock](https://github.com/psr-components/clock#errors), [container](https://github.com/psr-components/container#errors), [event-dispatcher](https://github.com/psr-components/event-dispatcher#errors), [http-client](https://github.com/psr-components/http-client#errors), [http-factory](https://github.com/psr-components/http-factory#errors), [http-handlers](https://github.com/psr-components/http-handlers#errors), [http-message](https://github.com/psr-components/http-message#errors), [link](https://github.com/psr-components/link#errors), [log](https://github.com/psr-components/log#errors), [simple-cache](https://github.com/psr-components/simple-cache#errors).

## Next steps

- Read the README of each package you use, linked from the table under [Installation](#installation).
- Read the [changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) for what each release changed.
- Report a bug or ask a question in the [issue tracker](https://github.com/psr-components/psr-components/issues), and report a security vulnerability privately as the [security policy](https://github.com/psr-components/psr-components/security/policy) describes.
- Send changes to the [monorepo](https://github.com/psr-components/psr-components); the package repositories are read-only.

---

Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE), at your option.
