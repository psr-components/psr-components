# psr-components/http-factory

PSR-17 HTTP factories for PHP 8.5. One `HttpFactory` implements all six factory interfaces and builds [psr-components/http-message](https://github.com/psr-components/http-message) objects. It is faster than nyholm/psr7 and guzzlehttp/psr7 on every method except `createStreamFromFile()` ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md)).

## Installation

```bash
composer require psr-components/http-factory
```

## Quickstart

```php
use PsrComponents\Http\Factory\HttpFactory;

$factory = new HttpFactory();

$request = $factory->createRequest('POST', 'https://api.example.com/users')
    ->withHeader('Content-Type', 'application/json')
    ->withBody($factory->createStream('{"name":"Ada"}'));
```

Pass the same instance wherever a library asks for a `RequestFactoryInterface`, `ResponseFactoryInterface`, `ServerRequestFactoryInterface`, `StreamFactoryInterface`, `UploadedFileFactoryInterface` or `UriFactoryInterface`.

## Usage

- Arguments are validated by http-message, so a bad method, status code, URI or header throws the same exception as `new`.
- `createServerRequest()` stores `$serverParams` as given and reads no headers from them. To build a request from `$_SERVER`, use `ServerRequest::fromGlobals()`.
- `createStreamFromFile()` opens any stream wrapper, including `php://`, so never pass it a path from a client.

## Testing

There are no fakes. `HttpFactory` does no I/O apart from `createStreamFromFile()`, so use the real one in tests.

## Errors

| Exception         | Thrown when                                                           |
| ----------------- | --------------------------------------------------------------------- |
| `InvalidUriType`  | `$uri` is neither a string nor a `UriInterface`                       |
| `InvalidResource` | `createStreamFromResource()` gets something other than an open stream |
| `InvalidFileMode` | the mode isn't a valid `fopen()` mode, such as `r`, `w+` or `rb`      |
| `FileNotOpened`   | the file is missing or a directory, or `fopen()` fails                |

The first three extend `InvalidArgumentException` and `FileNotOpened` extends `RuntimeException`, as PSR-17 expects. Everything else comes from http-message.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/http-factory/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
