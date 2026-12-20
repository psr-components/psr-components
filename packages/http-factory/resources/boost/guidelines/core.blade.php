@verbatim
## psr-components/http-factory

PSR-17 HTTP factories for PHP 8.5. One `HttpFactory` implements all six factory interfaces and builds psr-components/http-message objects.

### Quickstart

<code-snippet name="Quickstart" lang="php">
use PsrComponents\Http\Factory\HttpFactory;

$factory = new HttpFactory();

$request = $factory->createRequest('POST', 'https://api.example.com/users')
    ->withHeader('Content-Type', 'application/json')
    ->withBody($factory->createStream('{"name":"Ada"}'));
</code-snippet>

Pass the same instance wherever a library asks for a `RequestFactoryInterface`, `ResponseFactoryInterface`, `ServerRequestFactoryInterface`, `StreamFactoryInterface`, `UploadedFileFactoryInterface` or `UriFactoryInterface`.

### Usage

- Arguments are validated by http-message, so a bad method, status code, URI or header throws the same exception as `new`.
- `createServerRequest()` stores `$serverParams` as given and reads no headers from them. To build a request from `$_SERVER`, use `ServerRequest::fromGlobals()`.
- `createStreamFromFile()` opens any stream wrapper, including `php://`, so never pass it a path from a client.

### Testing

There are no fakes. `HttpFactory` does no I/O apart from `createStreamFromFile()`, so use the real one in tests.

### Best practices

- Type your code against `Psr\Http\Message\RequestFactoryInterface`, `Psr\Http\Message\ResponseFactoryInterface`, `Psr\Http\Message\ServerRequestFactoryInterface`, `Psr\Http\Message\StreamFactoryInterface`, `Psr\Http\Message\UploadedFileFactoryInterface` and `Psr\Http\Message\UriFactoryInterface` rather than psr-components classes, so any PSR-17 implementation can replace this one.
- Catch the specific exceptions in `PsrComponents\Http\Factory\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
