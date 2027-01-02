# psr-components/http-handlers

**A PSR-15 pipeline for PHP 8.5 that resolves middleware only when a request reaches it.** `Pipeline` runs middleware objects, closures, and container IDs. `Emitter` sends the response through PHP's SAPI.

- **Lazy by container ID.** List `ErrorPages::class`, and the pipeline asks your PSR-11 container for it only when a request reaches it.
- **Fast.** With object middleware, a request passes ten middleware in 0.49 μs, against 1.16 μs for relay/relay and 1.41 μs for laminas-stratigility ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#http-handlers)).
- **Mistakes fail at construction.** The constructor checks every entry without calling the container, and `InvalidMiddleware` names the entry's position.
- **One pipeline for every request.** A pipeline holds no per-request state, so one instance serves a long-running worker or many fibers.
- **An emitter that refuses a split response.** `emit()` throws before it sends a header that could split the response.

## Installation

```bash
composer require psr-components/http-handlers
```

## Quickstart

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
        static fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface => $next->handle($request)->withHeader('X-Frame-Options', 'DENY'),
        Router::class,
    ],
    fallback: new NotFoundPage(),
    container: new Container(),
);

new Emitter()->emit($app->handle(ServerRequest::fromGlobals()));
```

The container builds `ErrorPages` and `Router` when a request first reaches them, and `NotFoundPage` answers when every middleware passes the request on.

## Usage

- The pipeline keeps nothing the container returns, so the container decides how long middleware lives.
- Without a fallback, a request that every middleware passes on throws `RequestNotHandled`.
- `pipe()` returns a new pipeline with more middleware at the end.
- A pipeline is also middleware, so a group such as `new Pipeline([RequireLogin::class, RequireAdmin::class], container: $container)` can be an entry in another pipeline, at no cost per request.
- `Emitter::emit()` sends nothing and throws `HeadersAlreadySent` when output has started or an output buffer holds content.
- `emit()` throws `InvalidResponse` before it sends a header that could split the response, a `Status` header that CGI servers read as the status, or a reason phrase with a control character.
- A response header replaces any header of the same name set with `header()`. `Set-Cookie` is added instead, so PHP's session cookie survives.
- `emit()` sends no body for 1xx, 204, and 304 responses. It doesn't add `Content-Length`, drop bodies for `HEAD`, serve ranges, or compress.

## Testing

`FakeHandler` stands in for the next handler when you test a middleware on its own, and records every request it handles:

```php
use PsrComponents\Http\Handlers\Testing\FakeHandler;
use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\ServerRequest;

$next = new FakeHandler(new Response(200));

new RequireLogin()->process(new ServerRequest('GET', '/account')->withAttribute('user', $member), $next);

$next->assertHandled('GET /account', times: 1);
```

`assertHandled()` and `assertNotHandled()` take a pattern such as `"POST /orders/*"` or a closure, and `assertNothingHandled()` takes nothing. A failed assertion throws `Testing\AssertionFailed`, an `AssertionError`. An assertion that can never pass throws `Testing\InvalidExpectation`.

## Errors

| Exception            | Thrown when                                                                    |
| -------------------- | ------------------------------------------------------------------------------ |
| `InvalidMiddleware`  | an entry isn't middleware, or a container ID or closure returns something else |
| `RequestNotHandled`  | every middleware passed the request on and there is no fallback                |
| `HeadersAlreadySent` | output was sent or buffered before `emit()`                                    |
| `InvalidResponse`    | the response has a header, reason phrase, or body PHP can't send safely        |
| `InvalidChunkSize`   | `new Emitter()` gets a chunk size below 1                                      |

`InvalidMiddleware` extends `LogicException`, `RequestNotHandled` and `HeadersAlreadySent` extend `RuntimeException`, and the others extend `InvalidArgumentException`.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/http-handlers/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
