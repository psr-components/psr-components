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

`FakeClient` implements the same `ClientInterface` and answers from definitions instead of the network. It rejects the requests `Client` rejects, with the same `RequestError`, so a test cannot pass with a request the real client would refuse.

```php
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Testing\FakeClient;

$client = new FakeClient();
$client->respond('GET https://api.example.com/users/*', new Response(200, [], '{"id":42}'));
$client->respond('POST https://api.example.com/users', [new Response(503), new Response(201)]);
$client->fail('https://api.example.com/health', NetworkFailure::Timeout);

$sdk = new Sdk($client);
$sdk->createUser('Ada');

$client->assertSent('POST https://api.example.com/users', times: 1);
$client->assertSent(fn (RequestInterface $request): bool => $request->hasHeader('Idempotency-Key'));
$client->assertNotSent('DELETE *');
```

A pattern is a URI in which `*` matches anything, slashes and query included, optionally after a method; `*` alone matches every request. `FakeClient::respond()` takes a response, a list answered in order with the last repeated, or a closure that receives the request. `FakeClient::fail()` throws `NetworkError` with the failure you name. The first definition that matches answers; a request no definition matches fails the test and lists the definitions.

`FakeClient::sent()` returns every request in order, including ones that failed. `FakeClient::assertSent()`, `FakeClient::assertNotSent()` and `FakeClient::assertNothingSent()` throw `AssertionFailed`, which PHPUnit reports as a failure and counts as an assertion. `FakeClient::reset()` forgets the sent requests and keeps the definitions. An expectation that can never be met, such as an empty pattern or a negative `times`, throws `InvalidExpectation`; `InvalidExpectation::$expectation` names the argument.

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
