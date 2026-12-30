# psr-components/http-handlers

PSR-15 middleware for PHP 8.5. `Pipeline` runs middleware objects, closures, and container IDs that are resolved only when a request reaches them, and `Emitter` sends the response through PHP's SAPI. With object middleware, a pipeline handles a request more than twice as fast as relay/relay and laminas-stratigility ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#http-handlers)).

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

- The constructor checks every entry, without calling the container, and throws `InvalidMiddleware` with the entry's position. The pipeline keeps nothing the container returns, so the container decides how long middleware lives.
- Without a fallback, a request that every middleware passes on throws `RequestNotHandled`.
- `pipe()` returns a new pipeline with more middleware at the end. A pipeline is also middleware, so a group such as `new Pipeline([RequireLogin::class, RequireAdmin::class], container: $container)` can be an entry in another, at no cost per request.
- A pipeline holds no per-request state, so one instance can serve every request in a long-running worker or across fibers.
- `Emitter::emit()` sends nothing and throws `HeadersAlreadySent` when output has already started or an output buffer holds content.
- It also throws `InvalidResponse` before sending a header that could split the response, a `Status` header that CGI servers read as the status, or a reason phrase with a control character, which matters for responses from PSR-7 libraries that don't validate.
- Response headers replace any of the same name set with `header()`, except `Set-Cookie`, which is added, so PHP's session cookie survives.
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

`assertHandled()` and `assertNotHandled()` take a pattern such as `"POST /orders/*"` or a closure, and `assertNothingHandled()` takes nothing; a failed assertion throws `AssertionFailed`, and one that can never pass throws `InvalidExpectation`.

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
