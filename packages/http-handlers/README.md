# psr-components/http-handlers

**A PSR-15 middleware pipeline for PHP 8.5 with lazy container-resolved middleware, a response emitter, and a fake handler.**

`Pipeline` runs PSR-15 middleware in order and hands the request to a fallback handler at the end. Middleware can be objects, closures, or container IDs that are resolved only when a request reaches them. `Emitter` sends the response through PHP's SAPI, and `Testing\FakeHandler` stands in for the next handler when you test a middleware on its own.

It's part of [psr-components](https://github.com/psr-components/psr-components), a suite of lightning-fast PSR implementations for modern PHP applications.

- [Installation](#installation)
- [Quickstart](#quickstart)
- [Core concepts](#core-concepts)
- [Testing](#testing)
- [Errors](#errors)
- [Next steps](#next-steps)

## Installation

```bash
composer require psr-components/http-handlers
```

Requires PHP 8.5 or newer. The package depends on `psr/http-server-handler`, `psr/http-server-middleware`, `psr/http-message` and `psr/container`, and declares `psr/http-server-handler-implementation` and `psr/http-server-middleware-implementation`, so libraries that ask for "any PSR-15 implementation" accept it. It uses `psr/container` for the interface only; you don't need a container unless you list middleware by ID. It works with any PSR-7 implementation; the examples use [psr-components/http-message](https://github.com/psr-components/http-message).

## Quickstart

A front controller builds the request, runs the pipeline, and emits the response:

```php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use PsrComponents\Container\Container;
use PsrComponents\Http\Handlers\Emitter;
use PsrComponents\Http\Handlers\Pipeline;
use PsrComponents\Http\Message\ServerRequest;

$app = new Pipeline(
    [
        ErrorPages::class,
        StartSession::class,
        static fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface => $next->handle($request)->withHeader('X-Frame-Options', 'DENY'),
        Router::class,
    ],
    fallback: new NotFoundPage(),
    container: new Container(),
);

new Emitter()->emit($app->handle(ServerRequest::fromGlobals()));
```

`Pipeline::handle()` passes the request to `ErrorPages`, which passes it on to `StartSession`, then the closure, then `Router`. Any middleware can answer without calling the next one; when they all pass it on, `NotFoundPage` answers. `ErrorPages`, `StartSession` and `Router` are built by the container the first time a request reaches them. `Emitter::emit()` sends the status, the headers, and the body.

## Core concepts

### Middleware entries

Each entry in the list is one of three things:

- a `MiddlewareInterface` object, used as it is;
- a closure that takes the request and the next handler and returns a response;
- a string, which the pipeline passes to the container's `get()` each time a request reaches that entry.

A string entry costs nothing until it's needed: when `ErrorPages` answers early, `Router` is never built. The pipeline keeps nothing it resolves, so the container decides how long each middleware lives; psr-components/container returns the same shared instance every time. An exception from the container reaches you unchanged, and the next request asks the container again.

The constructor checks every entry and never calls the container. A value that can't be middleware, such as an integer, an object that isn't `MiddlewareInterface`, or a string when there is no container, throws `InvalidMiddleware` with the entry's position. So does a string that resolves to something other than middleware, and a closure that returns something other than a response; those throw when a request reaches them.

### The fallback

The fallback answers when every middleware passes the request on. It can be a `RequestHandlerInterface` or a closure that takes the request. A pipeline without one throws `RequestNotHandled`, which carries the request as the last middleware passed it on; the pipeline doesn't build a 404 itself because it doesn't depend on a PSR-7 implementation.

### Composing pipelines

`Pipeline::pipe()` returns a new pipeline with more entries at the end and leaves the original as it was. It carries PHP 8.5's `#[\NoDiscard]` attribute, so `$pipeline->pipe(new Auth());` on its own line, which adds nothing, makes PHP warn. A pipeline is also middleware: `Pipeline::process()` runs its entries and then hands the request to the handler it was given, ignoring its own fallback. That makes a group of middleware reusable:

```php
$admin = new Pipeline([RequireLogin::class, RequireAdmin::class], container: $container);

$app = new Pipeline([ErrorPages::class, $admin, AdminRouter::class], new NotFoundPage(), $container);
```

### Workers and fibers

A pipeline holds no state for a request, so one instance can serve every request in a long-running worker, and requests running at the same time in fibers never see each other's state. Middleware may call the next handler more than once, for example to retry, and each call runs the rest of the pipeline again.

Middleware that depends on per-request services gets them from a scope. With psr-components/container, build a pipeline over each scope; construction only checks the entries, so it costs microseconds:

```php
foreach ($requests as $request) {
    $scope = $container->scope();
    $response = new Pipeline($middleware, new NotFoundPage(), $scope)->handle($request);
}
```

### Emitting responses

`Emitter::emit()` checks first and sends nothing when it can't send everything: when PHP has already sent headers, or when an output buffer holds content that would go out ahead of the response, it throws `HeadersAlreadySent`. Empty buffers, such as the one `output_buffering` starts, are fine. A header name that isn't an HTTP token, a header value with a line break or NUL byte, which PHP would refuse to send, a reason phrase with a control character, which would make PHP drop the status line and send 200, a header named `Status` in any case, which PHP-FPM and other CGI servers read as the status in place of the response's own, and a body that can't be read throw `InvalidResponse`, also before anything is sent. Under CGI and FPM, a 200 response with a `Location` header reaches the web server with no status of its own, and the server may turn it into a redirect, so give a response that carries `Location` the 3xx status you mean. These checks matter for responses from other PSR-7 libraries, which may not validate what they hold.

Headers in the response win: each one replaces any header of the same name set earlier with `header()`, and repeated values are all sent. Headers the response doesn't mention stay, so headers PHP's session extension sets survive. `Set-Cookie` values are always added, never replaced, so a native session cookie and the response's own cookies all arrive. The status line goes out last, so PHP's automatic 302 for a `Location` header never overrides the response's status. It says `HTTP/1.0` for a 1.0 response and `HTTP/1.1` otherwise; the server speaks HTTP/2 or HTTP/3 to the client on its own. PHP appends its `default_charset` to a `text/*` `Content-Type` without a charset, so `text/plain` arrives as `text/plain;charset=UTF-8`; set `default_charset` to an empty string to turn that off.

Responses with a 1xx, 204, or 304 status get no body. Otherwise a seekable body is rewound, then read in chunks of 8192 bytes, or the size passed to `new Emitter(chunkSize: ...)`, with `flush()` after each. Before the body, the emitter ends empty plain output buffers so the body streams; compression buffers such as `ob_gzhandler` and `zlib.output_compression`, and buffers with a callback, stay in place. It doesn't add `Content-Length`, drop bodies for `HEAD`, serve ranges, or compress: those belong to middleware or the web server. It calls only PHP's own `header()` and output functions, so it works the same under FPM, Apache, and the built-in server.

### Performance

The pipeline builds its chain of handlers once, so handling a request allocates nothing in the pipeline itself. A pipeline listed directly inside another has its entries copied into the outer chain when the outer one is built, so nesting costs nothing per request. Each run passes a request through ten pass-through middleware and a fallback. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, Linux on Apple silicon), on 2026-12-19:

| Implementation | Time per request |
| --- | --- |
| psr-components | 0.49 μs |
| psr-components, nested in another pipeline | 0.51 μs |
| psr-components, every entry a container ID | 1.20 μs |
| relay/relay | 1.16 μs |
| laminas-stratigility | 1.41 μs |

CI fails a change that makes the plain pipeline take more than 1.10 times the faster of relay/relay and laminas-stratigility, and reports the nested and container ID rows without gating. Run `composer bench` in the monorepo to measure on your own machine.

## Testing

`Testing\FakeHandler` is the next handler for a middleware under test. It returns a response you give it, or one a closure builds from the request, and records every request it handled:

```php
use PsrComponents\Http\Handlers\Testing\FakeHandler;
use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\ServerRequest;

it('sends guests to the login page', function (): void {
    $next = new FakeHandler(new Response(200));

    $response = new RequireLogin()->process(new ServerRequest('GET', '/account'), $next);

    expect($response->getStatusCode())->toBe(302);
    $next->assertNothingHandled();
});

it('lets members through', function (): void {
    $next = new FakeHandler(new Response(200));
    $request = new ServerRequest('GET', '/account?tab=billing')->withAttribute('user', new Member());

    new RequireLogin()->process($request, $next);

    $next->assertHandled('GET /account?tab=billing', times: 1);
});
```

`FakeHandler::handle()` returns the response and rewinds its body. `FakeHandler::handled()` returns every request in order, and `FakeHandler::reset()` forgets them.

- `FakeHandler::assertHandled()` passes when a request matched, `$times` times if you pass it.
- `FakeHandler::assertNotHandled()` passes when no request matched, and `FakeHandler::assertNothingHandled()` when nothing was handled.

A pattern is a path with `*` wildcards, optionally after a method: `"POST /orders/*"`, `"/orders/7?page=2"`, or `"*"` for every request. It matches the path and the query; the scheme and host are ignored. A closure that takes the request and returns `true` or `false` works in place of a pattern.

A failed assertion throws `AssertionFailed`, which PHPUnit reports as a failure, with every handled request in the message. A passing one counts as an assertion when PHPUnit is loaded. An expectation that can never pass, such as an empty pattern, a negative `$times` or a match closure that returns something other than `true` or `false`, throws `InvalidExpectation`, and so does a response closure that returns something other than a response.

To test a whole pipeline, pass a `FakeHandler` as the fallback.

## Errors

`InvalidExpectation` and `AssertionFailed` live in `PsrComponents\Http\Handlers\Testing`; the others live in `PsrComponents\Http\Handlers\Exceptions`. Each exception carries its context in `readonly` properties and says what to do next. The package throws the exceptions in `PsrComponents\Http\Handlers\Exceptions` itself, so their constructors are marked `@internal` and aren't part of the public API.

| Exception | Extends | Thrown when | Context |
| --- | --- | --- | --- |
| `RequestNotHandled` | `RuntimeException` | every middleware passed the request on and the pipeline has no fallback | `RequestNotHandled::$request` |
| `InvalidMiddleware` | `LogicException` | an entry isn't middleware, a string entry has no container or resolves to something else, or a closure returns something other than a response | `InvalidMiddleware::$position`, `InvalidMiddleware::$entry`, `InvalidMiddleware::$reason` |
| `HeadersAlreadySent` | `RuntimeException` | output was sent or buffered before `emit()` | `HeadersAlreadySent::$outputFile`, `HeadersAlreadySent::$outputLine`, `HeadersAlreadySent::$reason` |
| `InvalidResponse` | `InvalidArgumentException` | a header name isn't a token or is `Status`, a header value holds a line break or NUL byte, the reason phrase holds a control character, or the body can't be read | `InvalidResponse::$response`, `InvalidResponse::$reason` |
| `InvalidChunkSize` | `InvalidArgumentException` | `new Emitter()` gets a chunk size below 1 | `InvalidChunkSize::$chunkSize` |
| `InvalidExpectation` | `InvalidArgumentException` | a `FakeHandler` expectation can never pass | `InvalidExpectation::$expectation`: `pattern`, `times`, `response` or `match` |
| `AssertionFailed` | `AssertionError` | a `FakeHandler` assertion failed | the message |

`InvalidMiddleware::$position` counts from 0; the fallback's position is the number of middleware entries. `HeadersAlreadySent::$outputFile` and `HeadersAlreadySent::$outputLine` are `null` when the cause is buffered output.

## Next steps

- Read the [PSR-15 specification](https://www.php-fig.org/psr/psr-15/) for the full interface contract.
- Build server requests with [psr-components/http-message](https://github.com/psr-components/http-message).
- Resolve middleware lazily with [psr-components/container](https://github.com/psr-components/container).
- Read the [psr-components overview](https://github.com/psr-components/psr-components) for the rest of the suite.
- Read the [changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) for what each release changed.
- Report problems or ask questions in the [monorepo issue tracker](https://github.com/psr-components/psr-components/issues), and report a security vulnerability privately as the [security policy](https://github.com/psr-components/psr-components/security/policy) describes.

---

Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE), at your option.
