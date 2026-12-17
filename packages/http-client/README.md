# psr-components/http-client

**A PSR-18 HTTP client for PHP 8.5 on native sockets, with safe redirects, decompression, keep-alive and a fake that asserts on sent requests.**

It's part of [psr-components](https://github.com/psr-components/psr-components), a suite of lightning-fast PSR implementations for modern PHP applications.

- [Installation](#installation)
- [Quickstart](#quickstart)
- [Core concepts](#core-concepts)
- [Testing](#testing)
- [Errors](#errors)
- [Next steps](#next-steps)

## Installation

```bash
composer require psr-components/http-client
```

Requires PHP 8.5 or newer with ext-openssl.

## Quickstart

```php
use PsrComponents\Http\Client\Client;

$client = new Client(timeout: 30);
$response = $client->sendRequest($request);
```

`Client::sendRequest()` returns every response the server sends, including 4xx and 5xx ones, and throws only when it gets no usable response.

## Core concepts

### Options

`Client` takes `connectTimeout` and `timeout` in seconds, and `redirects`, the most redirects it follows. A value it cannot honour throws `InvalidOption`, whose `$option` names the option.

### TLS

`Tls` verifies servers against the system's trusted authorities, or against `Tls::$caFile` and `Tls::$caPath` when you set them. `Tls::$verify` is true unless you build it with `Tls::insecure()`, the only way to turn verification off.

## Testing

## Errors

| Exception | PSR-18 interface | When |
|---|---|---|
| `RequestError` | `RequestExceptionInterface` | The request cannot be sent: no scheme or host, a scheme other than http or https, or a header with a line break. |
| `NetworkError` | `NetworkExceptionInterface` | No response arrived. `NetworkError::$failure` says why and `NetworkError::$sent` says whether the request may have reached the server. |
| `ResponseError` | `ClientExceptionInterface` | The server's response is malformed. |
| `InvalidOption` | none | A constructor option is out of range. |

Messages name the request by method and URI, without credentials, query string or fragment, so they are safe to log. `RequestError::$request`, `NetworkError::$request` and `ResponseError::$request` hold the request, also returned by `RequestError::getRequest()`, `NetworkError::getRequest()` and `ResponseError::getRequest()`.

`NetworkFailure` is one of `NetworkFailure::Resolve`, `NetworkFailure::Connect`, `NetworkFailure::Tls`, `NetworkFailure::Timeout` and `NetworkFailure::Closed`. `NetworkFailure::sent()` is false for the first three: the request never left.

## Next steps
