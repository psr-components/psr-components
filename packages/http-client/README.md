# psr-components/http-client

A PSR-18 HTTP client for PHP 8.5 that speaks HTTP/1.1 and HTTP/2 over PHP's own sockets and TLS, and opt-in HTTP/3 over QUIC written in PHP, without ext-curl. It follows redirects without leaking credentials, keeps connections alive, sends requests concurrently, retries only what is safe to retry, and ships a `FakeClient` that asserts on what your code sent. It is faster than Guzzle and Symfony HttpClient on every benchmarked HTTP/1.1 and HTTP/2 request, and over HTTP/3 with the optional `psr_http` extension ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#http-client)).

## Installation

```bash
composer require psr-components/http-client
```

## Quickstart

```php
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Factory\HttpFactory;

$client = new Client();
$factory = new HttpFactory();

$request = $factory->createRequest('GET', 'https://api.example.com/users/42')
    ->withHeader('Accept', 'application/json');

$user = json_decode((string) $client->sendRequest($request)->getBody(), true, flags: JSON_THROW_ON_ERROR);
```

`sendRequest()` returns every response, 4xx and 5xx included, and throws only when no usable response arrives.

## Usage

- `timeout` (30 seconds) covers the whole call, redirects included, and `connectTimeout` (10 seconds) each new connection: its DNS lookup, the connect and the TLS handshake together, over TCP and HTTP/3.
- Up to 5 redirects are followed; pass `redirects: 0` to get every 3xx back. A redirect from https to http is never followed.
- `Authorization`, `Cookie`, credentials in the URI and any header whose name contains a word such as `key`, `token`, `secret` or `auth` never follow a redirect to another origin. Name other credential headers in `credentialHeaders`.
- A 307 or 308 to another origin resends the body. When a body holds secrets, or you fetch URLs your users supply, check each hop with `redirectPolicy`.
- Response bodies have no size limit. Set `maxBodySize` when someone else chooses the URL.
- HTTP/2 is negotiated over TLS. Pass `http2: Http2::Off` for HTTP/1.1 only, or `Http2::PriorKnowledge` for HTTP/2 without TLS.
- HTTP/3 is off by default. `http3: Http3::Negotiate` moves an origin to HTTP/3 once it advertises it, falling back to TCP when the QUIC handshake fails, or after a request on a fresh HTTP/3 connection fails before its response; pass a PSR-16 cache as `altSvc` to share what the client learns across processes. `Http3::Only` sends every https request over HTTP/3. See [HTTP/3](docs/http3.md). The optional [`psr_http` extension](docs/http3.md#faster-http3-with-the-psr_http-extension) runs QUIC in C for faster HTTP/3.
- With ext-zlib loaded, the client asks for gzip and deflate and returns the decoded body, unless you set `Accept-Encoding` or `Range` yourself.
- `Tls::insecure()` is the only way to turn off certificate verification. TLS 1.2 is offered only with ECDHE and AEAD suites; `new Tls(legacy: true)` also offers the older suites that some servers still offer alone, and a handshake failure that may need it says so.
- There is no proxy support and no cookie jar.
- `resolver` takes any `ResolverInterface` of `psr-components/dns`, such as `new Resolver(servers: ['1.1.1.1'])`, `Resolver::system(logger: $logger)` or, in tests, a `FakeResolver`. By default every `Client` of the process shares one `Resolver::system()`. On Windows the default is PHP's own blocking lookup, which CI does not test and which finds IPv6 addresses only with ext-sockets loaded.
- A host is a name or an IP address, and an IPv4 address is written as four decimal numbers: a host whose last label is a number, such as `http://127.1/` or `0x7f.0.0.1`, fails with `NetworkFailure::Resolve`, and so does a host outside ASCII, which `idn_to_ascii()` converts, a host in brackets that is not an IPv6 address, and a host that holds a control character or a space. An IPv6 host with a zone, such as `fe80::1%en0` from a PSR-7 URI that allows one, is dialled with its zone and sends no server name, and its certificate is checked against the address without the zone. A port outside 1 to 65535 fails with `NetworkFailure::Connect`, and so does a connect that no address accepts, whose message lists each address tried and what it answered.
- A response whose connection is reset before it is complete fails with `NetworkFailure::Closed`, a body that runs to the close of the connection included, so a cut body is never returned as whole.
- Inside a task of `psr-components/async`, a request suspends only that task: other tasks run while it waits, and canceling the task, or a timeout of a scope around it, ends the request at its next wait and frees its connection. Opening a connection blocks no other task on either protocol: the host is looked up through the client's `resolver`, a TCP connection tries every address the lookup returns, each attempt 250 ms after the one before, and HTTP/3 connects to the first. On Windows the default `resolver` is PHP's own lookup, which blocks. Anywhere else the call blocks until it returns, in a Fiber of another scheduler too. Use one `Client` from one runtime at a time: a request sent under a runtime nested inside a task waits, until its timeout, for a connection that a task of the outer runtime holds.
- On PHP 8.6 or later, except on Windows, the client waits on sockets with `Io\Poll`. On PHP 8.5, and on Windows on every PHP version, it uses `stream_select()`, which cannot watch a descriptor numbered 1,024 or higher: a request on such a socket throws `NetworkError`, which says so.

### Retries

`Client` never retries on its own. `Client::resilient()` wraps it in a `RetryingClient`, and optionally a `CircuitBreakingClient` and an `ObservedClient` that reports to a PSR-14 dispatcher or a PSR-3 logger:

```php
$client = Client::resilient(new Client(timeout: 10), retries: 3, circuitBreaker: true, logger: $logger);
```

[Retries and circuit breaking](docs/resilience.md) explains which requests are retried, when the circuit opens and how to test both.

### Concurrent requests

`Client::concurrently()` sends many requests through any PSR-18 client, overlapping their network waits when `Client` is at the bottom of the stack:

```php
$responses = Client::concurrently($client, [
    'user' => $factory->createRequest('GET', 'https://api.example.com/user'),
    'orgs' => $factory->createRequest('GET', 'https://api.example.com/user/orgs'),
], limit: 10);

$responses->throwIfAnyFailed();
$user = $responses->responses['user'];
```

One failure never stops the others: it lands in `$responses->failures` under the request's key. A request is pulled from a generator only while fewer than `limit` are unfinished and starts as soon as it is pulled, so through a client that never waits it is sent before the next is pulled. Through `Client`, a request that starts on an idle HTTP/1.1 connection, or on an HTTP/2 connection with no stream open, is written at once, and one that needs a new connection begins to connect. The rest of that connection's opening, a request on an HTTP/2 connection that already has a stream open, and a request that waits for a connection, because its origin has `connectionsPerOrigin` in use or may share one still opening, go out the next time the batch waits: when `limit` requests are unfinished, when the generator ends, or when the generator waits through `psr-components/async`. Once the generator, or any iterable other than an array, has spent more than a millisecond in all handing over requests since the batch last waited, the batch waits one turn after the next request it starts, if any request is unfinished. That turn lets started requests go out and their responses or failures arrive before later pulls, and an exception that is not a client exception stops the pulling sooner. An array, or a generator that hands its requests over at once, never adds it.

## Testing

```php
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Message\Response;

$client = new FakeClient();
$client->respond('GET https://api.example.com/users/*', new Response(200, [], '{"id":42}'));
$client->respond('POST https://api.example.com/users', [new Response(503), new Response(201)]);
$client->fail('https://api.example.com/health', NetworkFailure::Timeout);

(new UsersApi($client))->create('Ada');

$client->assertSent('POST https://api.example.com/users', times: 1);
```

`assertSent()`, `assertNotSent()` and `assertNothingSent()` throw `AssertionFailed`, and so does a request that no definition matches.

## Errors

| Exception       | Thrown when                                                                                                                                                                                          |
| --------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `RequestError`  | the request is invalid and can't be sent                                                                                                                                                             |
| `NetworkError`  | DNS, connect, TLS, the timeout or an early close left no response                                                                                                                                    |
| `ResponseError` | the response is malformed, too large or doesn't decompress                                                                                                                                           |
| `CircuitOpen`   | `CircuitBreakingClient` refused a request to a failing origin                                                                                                                                        |
| `BatchFailed`   | `Responses::throwIfAnyFailed()` found failed requests                                                                                                                                                |
| `InvalidOption` | an option is out of range or malformed, a `redirectPolicy` returns something other than a bool, or code a request runs for an option or for its body suspends its Fiber outside psr-components/async |

`InvalidOption` extends `InvalidArgumentException` and the rest extend `RuntimeException`, implementing PSR-18's `RequestExceptionInterface` (`RequestError`), `NetworkExceptionInterface` (`NetworkError`, `CircuitOpen`) or `ClientExceptionInterface` (`ResponseError`, `BatchFailed`).

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/http-client/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
