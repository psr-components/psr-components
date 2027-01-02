# psr-components/http-client

**A PSR-18 client for PHP 8.5 that speaks HTTP/1.1, HTTP/2, and HTTP/3 without ext-curl.** It keeps connections alive, follows redirects without leaking credentials, sends requests concurrently, and retries only what is safe to retry.

- **Faster than the curl clients.** A GET on an open connection takes 22 μs, against 45 μs for Guzzle and 54 μs for Symfony HttpClient. `Client` is faster than both on every benchmarked HTTP/1.1 and HTTP/2 request ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#http-client)).
- **HTTP/3 with nothing to compile.** `http3: Http3::Negotiate` turns it on, over QUIC written in PHP. The optional [`psr_http` extension](docs/http3.md#faster-http3-with-the-psr_http-extension) runs QUIC in C, and HTTP/3 is then faster than libcurl's on every benchmarked request.
- **Credentials stay with their origin.** `Authorization`, `Cookie`, and any header named like a key or a token never follow a redirect to another origin. No redirect goes from https to http.
- **Concurrency in plain code.** `Client::concurrently()` sends a batch at once and files each failure under its request's key. Inside a task of [psr-components/async](https://github.com/psr-components/async), a request suspends only that task.
- **Tests without a server.** `FakeClient` answers by method and URL pattern, plays failures, and asserts on what your code sent.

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

### Options

`new Client()` works as it is. Each option is a named argument:

| Option              | Default                                    | What it does                                                                                                                                                                                                       |
| ------------------- | ------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `timeout`           | 30 seconds                                 | Bounds the whole call, redirects included.                                                                                                                                                                         |
| `connectTimeout`    | 10 seconds                                 | Bounds the DNS lookup, the connect, and the TLS handshake of each new connection together.                                                                                                                         |
| `redirects`         | 5                                          | The most redirects to follow. `0` returns every 3xx.                                                                                                                                                               |
| `credentialHeaders` | none                                       | More headers that never follow a redirect to another origin. `Authorization`, `Cookie`, credentials in the URI and any header whose name contains a word such as `key`, `token`, `secret` or `auth` never do.       |
| `redirectPolicy`    | none                                       | A closure that allows or refuses each hop. A 307 or 308 to another origin resends the body, so set it when a body holds secrets or you fetch URLs your users supply.                                                |
| `maxBodySize`       | no limit                                   | Caps a response body. Set it when someone else chooses the URL.                                                                                                                                                    |
| `http2`             | `Http2::Negotiate`                         | Negotiates HTTP/2 over TLS. `Http2::Off` keeps HTTP/1.1, and `Http2::PriorKnowledge` speaks HTTP/2 without TLS.                                                                                                    |
| `http3`             | `Http3::Off`                               | `Http3::Negotiate` uses HTTP/3 once an origin advertises it, and `Http3::Only` sends every https request over it.                                                                                                  |
| `tls`               | `new Tls()`                                | Offers TLS 1.2 only with ECDHE and AEAD suites. `new Tls(legacy: true)` adds the older suites, and a handshake failure that may need it says so. `Tls::insecure()` is the only way to turn off certificate verification. |
| `resolver`          | one `Resolver::system()` for the process   | Any `ResolverInterface` of [psr-components/dns](https://github.com/psr-components/dns), such as `new Resolver(servers: ['1.1.1.1'])` or a `FakeResolver`. On Windows, the [default differs](docs/connections.md#lookups-on-windows).            |

- With ext-zlib loaded, the client asks for gzip and deflate and returns the decoded body, unless you set `Accept-Encoding` or `Range` yourself.
- There is no proxy support and no cookie jar.
- [Connections](docs/connections.md) says how the client opens a connection, which [hosts](docs/connections.md#hosts) and ports it accepts, and its [limits](docs/connections.md#limits).

### Retries

`Client` never retries on its own. `Client::resilient()` adds retries and, optionally, a circuit breaker, PSR-14 events and PSR-3 logs:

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

One failure never stops the others: it lands in `$responses->failures` under the request's key.

Inside a task of [psr-components/async](https://github.com/psr-components/async), a plain `sendRequest()` suspends only that task. Canceling the task, or a timeout of a scope around it, ends the request at its next wait and frees its connection. [Concurrent requests](docs/concurrency.md) covers batches of generators, tasks, and runtimes.

### HTTP/3

```php
use PsrComponents\Http\Client\{Client, Http3};

$client = new Client(http3: Http3::Negotiate);
```

An origin moves to HTTP/3 once it advertises it, and falls back to TCP when QUIC fails. QUIC runs in PHP and needs only ext-openssl. With the optional `psr_http` extension, HTTP/3 is faster than over libcurl. Without it, HTTP/3 is slower.

No third party has audited the HTTP/3 code. [HTTP/3](docs/http3.md) has the details and the [limits of this version](docs/http3.md#limits-of-this-version).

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
