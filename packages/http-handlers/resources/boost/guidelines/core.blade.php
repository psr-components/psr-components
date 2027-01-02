@verbatim
## psr-components/http-handlers

**A PSR-15 pipeline for PHP 8.5 that resolves middleware only when a request reaches it.** `Pipeline` runs middleware objects, closures, and container IDs. `Emitter` sends the response through PHP's SAPI.

### Quickstart

<code-snippet name="Quickstart" lang="php">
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
</code-snippet>

The container builds `ErrorPages` and `Router` when a request first reaches them, and `NotFoundPage` answers when every middleware passes the request on.

### Usage

- The pipeline keeps nothing the container returns, so the container decides how long middleware lives.
- Without a fallback, a request that every middleware passes on throws `RequestNotHandled`.
- `pipe()` returns a new pipeline with more middleware at the end.
- A pipeline is also middleware, so a group such as `new Pipeline([RequireLogin::class, RequireAdmin::class], container: $container)` can be an entry in another pipeline, at no cost per request.
- `Emitter::emit()` sends nothing and throws `HeadersAlreadySent` when output has started or an output buffer holds content.
- `emit()` throws `InvalidResponse` before it sends a header that could split the response, a `Status` header that CGI servers read as the status, or a reason phrase with a control character.
- A response header replaces any header of the same name set with `header()`. `Set-Cookie` is added instead, so PHP's session cookie survives.
- `emit()` sends no body for 1xx, 204, and 304 responses. It doesn't add `Content-Length`, drop bodies for `HEAD`, serve ranges, or compress.

### Testing

`FakeHandler` stands in for the next handler when you test a middleware on its own, and records every request it handles:

<code-snippet name="Testing with FakeHandler" lang="php">
use PsrComponents\Http\Handlers\Testing\FakeHandler;
use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\ServerRequest;

$next = new FakeHandler(new Response(200));

new RequireLogin()->process(new ServerRequest('GET', '/account')->withAttribute('user', $member), $next);

$next->assertHandled('GET /account', times: 1);
</code-snippet>

`assertHandled()` and `assertNotHandled()` take a pattern such as `"POST /orders/*"` or a closure, and `assertNothingHandled()` takes nothing. A failed assertion throws `Testing\AssertionFailed`, an `AssertionError`. An assertion that can never pass throws `Testing\InvalidExpectation`.

### Best practices

- Type your code against `Psr\Http\Server\RequestHandlerInterface` and `Psr\Http\Server\MiddlewareInterface` rather than psr-components classes, so any PSR-15 implementation can replace this one.
- In tests, use `PsrComponents\Http\Handlers\Testing\FakeHandler` instead of a mock, and check what your code did with its `assert*()` methods.
- Methods marked `#[\NoDiscard]` return a new instance and leave the original unchanged, so always use their return value.
- Catch the specific exceptions in `PsrComponents\Http\Handlers\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
