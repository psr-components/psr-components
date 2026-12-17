# psr-components/http-factory

**PSR-17 HTTP factories for PHP 8.5, building psr-components/http-message objects.**

## Installation

```bash
composer require psr-components/http-factory
```

## Quickstart

```php
use PsrComponents\Http\Factory\HttpFactory;

$request = new HttpFactory()->createRequest('GET', 'https://api.example.com/');
```

## Core concepts

`HttpFactory` implements all six PSR-17 interfaces: `createRequest()`, `createResponse()`, `createServerRequest()`, `createStream()`, `createStreamFromFile()`, `createStreamFromResource()`, `createUploadedFile()` and `createUri()`.

## Errors

- `InvalidUriType` is thrown when a URI is neither a string nor a `UriInterface`; `$exception->type` names what it got.

## Next steps

- Read the [PSR-17 specification](https://www.php-fig.org/psr/psr-17/).
