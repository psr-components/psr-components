# psr-components/http-factory

**PSR-17 HTTP factories for PHP 8.5: one object that builds every psr-components/http-message type.**

SDKs that send HTTP requests usually ask for PSR-17 factories instead of constructing messages themselves, so whoever installs the SDK chooses the PSR-7 implementation. That leaves the SDK with up to six constructor parameters to fill. `HttpFactory` implements all six PSR-17 interfaces, so one instance satisfies every one of them, and it builds [psr-components/http-message](https://github.com/psr-components/http-message) objects, with that package's strict header and URI validation. It passes the official PSR-17 conformance suite.

It's part of [psr-components](https://github.com/psr-components/psr-components), a suite of lightning-fast PSR implementations for modern PHP applications.

- [Installation](#installation)
- [Quickstart](#quickstart)
- [Core concepts](#core-concepts)
- [Testing](#testing)
- [Errors](#errors)
- [Next steps](#next-steps)

## Installation

```bash
composer require psr-components/http-factory
```

Requires PHP 8.5 or newer. The package depends on `psr/http-factory`, `psr/http-message` and `psr-components/http-message`, and declares `psr/http-factory-implementation`, so libraries that ask for "any PSR-17 implementation" accept it.

## Quickstart

Type your SDK against the PSR-17 interfaces it needs:

```php
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class UsersApi
{
    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
    ) {}

    public function create(string $name): int
    {
        $request = $this->requests->createRequest('POST', 'https://api.example.com/v1/users')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streams->createStream(json_encode(['name' => $name], JSON_THROW_ON_ERROR)));

        return $this->client->sendRequest($request)->getStatusCode();
    }
}
```

Then pass the same `HttpFactory` for both factories:

```php
use PsrComponents\Http\Factory\HttpFactory;

$factory = new HttpFactory();
$api = new UsersApi($client, $factory, $factory);
```

## Core concepts

### One class, six interfaces

`HttpFactory` implements `RequestFactoryInterface`, `ResponseFactoryInterface`, `ServerRequestFactoryInterface`, `StreamFactoryInterface`, `UploadedFileFactoryInterface` and `UriFactoryInterface`. Nothing it holds ever changes, so you can share one instance everywhere, and a container needs a single entry for all six.

| Method | Returns |
| --- | --- |
| `createRequest($method, $uri)` | a `Request`, with `Host` taken from the URI |
| `createResponse($code, $reasonPhrase)` | a `Response`; an empty reason phrase becomes the standard one |
| `createServerRequest($method, $uri, $serverParams)` | a `ServerRequest` |
| `createStream($content)` | a `Stream` holding the string |
| `createStreamFromFile($filename, $mode)` | a `Stream` over the opened file |
| `createStreamFromResource($resource)` | a `Stream` over the resource |
| `createUploadedFile($stream, $size, ...)` | an `UploadedFile`; with no size, the stream's size. The stream must be readable |
| `createUri($uri)` | a `Uri` |

`$uri` may be a string or any `UriInterface`; a URI object is used as it is.

### Validation is http-message's

Every method hands its arguments to the http-message constructor, so a bad method, status code, URI or upload error code throws the same exception it would from `new`. The factory adds checks only where http-message has nothing to judge: the type of `$uri` and `$resource`, and opening a file.

### Server params are stored, not read

`createServerRequest()` keeps `$serverParams` exactly as given, as PSR-17 requires. It doesn't take headers, a method or a URI from them: `createServerRequest('POST', '/users', ['HTTP_HOST' => 'example.com'])` has no `Host` header. To build a request from `$_SERVER`, use `ServerRequest::fromGlobals()` from http-message.

### Opening files

`createStreamFromFile()` checks the mode before it touches the disk, refuses directories, and turns a failed `fopen()` into an exception instead of a PHP warning. It opens whatever PHP can open, including `php://` and other stream wrappers, so never pass it a path that came from a client.

### Performance

The benchmarks compare each method with nyholm/psr7's `Psr17Factory`, the fastest widely used implementation, and guzzlehttp/psr7's `HttpFactory`. CI fails a change that makes psr-components take more than 1.10 times the faster of Nyholm's and Guzzle's times on any row except opening a file, which it reports without gating: `createStreamFromFile()` checks the path with one `stat()` call so it can refuse a directory, where Nyholm opens the directory and fails on the first read. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, Linux on Apple silicon), on 2026-12-20:

| Operation | psr-components | Nyholm | Guzzle |
|---|---|---|---|
| `createRequest()` from a URI string | 0.65 μs | 0.87 μs | 2.71 μs |
| `createRequest()` from a `UriInterface` | 0.35 μs | 0.43 μs | 0.66 μs |
| `createResponse()` | 0.09 μs | 0.15 μs | 0.21 μs |
| `createStream()` with 1 KB of JSON | 0.08 μs | 0.47 μs | 1.06 μs |
| `createStreamFromFile()`, then `close()` | 2.38 μs | 2.02 μs | 2.80 μs |
| `createUri()` | 0.35 μs | 0.41 μs | 1.99 μs |
| `createServerRequest()` with 18 server params | 0.69 μs | 0.97 μs | 3.15 μs |

## Testing

This package has no fakes. `HttpFactory` has no I/O apart from `createStreamFromFile()`, so the real class is the best test double: pass it wherever your code wants a PSR-17 factory and assert on the messages your code builds.

```php
use PsrComponents\Http\Factory\HttpFactory;

it('sends the user as JSON', function (): void {
    $client = new RecordingClient();
    $factory = new HttpFactory();

    new UsersApi($client, $factory, $factory)->create('Ada');

    expect((string) $client->lastRequest()->getBody())->toBe('{"name":"Ada"}');
});
```

## Errors

Arguments that PSR-17 rejects throw an `InvalidArgumentException` subclass, and a file that can't be opened throws a `RuntimeException` subclass. The factory's own exceptions live in `PsrComponents\Http\Factory\Exceptions`; every other exception comes from http-message, unchanged, and its README lists them. The package throws the exceptions in `PsrComponents\Http\Factory\Exceptions` itself, so their constructors are marked `@internal` and aren't part of the public API.

| Exception | Extends | Thrown when | Context |
| --- | --- | --- | --- |
| `InvalidUriType` | `InvalidArgumentException` | `$uri` is neither a string nor a `UriInterface` | `InvalidUriType::$type` |
| `InvalidResource` | `InvalidArgumentException` | `createStreamFromResource()` gets something other than an open stream resource; pass strings to `createStream()` | `InvalidResource::$type` |
| `InvalidFileMode` | `InvalidArgumentException` | the mode isn't `r`, `w`, `a`, `x` or `c`, optionally with `+` and the flags `b`, `t`, `e` or `n`. PHP also opens modes such as `rw`, but reads only their first letter, so the factory rejects them rather than build a stream that claims to be writable | `InvalidFileMode::$mode` |
| `FileNotOpened` | `RuntimeException` | the filename is empty, names a directory, or `fopen()` fails; the message gives the first reason PHP reported | `FileNotOpened::$filename`, `FileNotOpened::$mode`, and `FileNotOpened::$reason` |

## Next steps

- Read the [PSR-17 specification](https://www.php-fig.org/psr/psr-17/) for the full interface contract.
- Read the [http-message README](https://github.com/psr-components/http-message) for the objects this package builds.
- Read the [psr-components overview](https://github.com/psr-components/psr-components) for the rest of the suite.
- Read the [changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) for what each release changed.
- Report problems or ask questions in the [monorepo issue tracker](https://github.com/psr-components/psr-components/issues), and report a security vulnerability privately as the [security policy](https://github.com/psr-components/psr-components/security/policy) describes.

---

Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE), at your option.
