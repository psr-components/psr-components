# psr-components/http-factory

**All six PSR-17 factories for PHP 8.5 in one class.** `HttpFactory` builds [psr-components/http-message](https://github.com/psr-components/http-message) objects and validates as they do.

- **One object for every factory parameter.** Pass the same `HttpFactory` wherever a library asks for a PSR-17 factory.
- **Fast.** `createRequest()` from a URI string takes 0.65 μs, against 0.87 μs for nyholm/psr7 and 2.71 μs for guzzlehttp/psr7. It is faster than both on every method except `createStreamFromFile()` ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#http-factory)).
- **The same checks as `new`.** A bad method, status code, URI, or header throws the same exception as the message's constructor.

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

## Usage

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

The first three extend `InvalidArgumentException` and `FileNotOpened` extends `RuntimeException`, as PSR-17 expects.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/http-factory/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
