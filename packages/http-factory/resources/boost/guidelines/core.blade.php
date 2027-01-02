@verbatim
## psr-components/http-factory

**All six PSR-17 factories for PHP 8.5 in one class.** `HttpFactory` builds psr-components/http-message objects and validates as they do.

### Quickstart

<code-snippet name="Quickstart" lang="php">
use PsrComponents\Http\Factory\HttpFactory;

$factory = new HttpFactory();

$request = $factory->createRequest('POST', 'https://api.example.com/users')
    ->withHeader('Content-Type', 'application/json')
    ->withBody($factory->createStream('{"name":"Ada"}'));
</code-snippet>

### Usage

- `createServerRequest()` stores `$serverParams` as given and reads no headers from them. To build a request from `$_SERVER`, use `ServerRequest::fromGlobals()`.
- `createStreamFromFile()` opens any stream wrapper, including `php://`, so never pass it a path from a client.

### Testing

There are no fakes. `HttpFactory` does no I/O apart from `createStreamFromFile()`, so use the real one in tests.

### Best practices

- Type your code against `Psr\Http\Message\RequestFactoryInterface`, `Psr\Http\Message\ResponseFactoryInterface`, `Psr\Http\Message\ServerRequestFactoryInterface`, `Psr\Http\Message\StreamFactoryInterface`, `Psr\Http\Message\UploadedFileFactoryInterface` and `Psr\Http\Message\UriFactoryInterface` rather than psr-components classes, so any PSR-17 implementation can replace this one.
- Catch the specific exceptions in `PsrComponents\Http\Factory\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
