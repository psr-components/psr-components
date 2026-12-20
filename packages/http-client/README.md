# psr-components/http-client

**A PSR-18 HTTP client for PHP 8.5 on native sockets, with safe redirects, decompression, keep-alive and a fake that asserts on sent requests.**

An SDK shouldn't pick its users' HTTP stack: it accepts whatever `ClientInterface` the app hands it. What it needs from an HTTP package is a default that works with no configuration and no ext-curl, safe behaviour it doesn't have to reimplement, errors that say whether a retry is safe, and a fake to prove in tests what it sent. This package is those: `Client`, which speaks HTTP/1.1 and HTTP/2 over PHP's own sockets and TLS, and `FakeClient`, which answers from definitions and asserts on the requests it received.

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

Requires PHP 8.5 or newer with ext-openssl. The package depends on `psr/http-client`, `psr/http-factory`, `psr/http-message`, `psr/clock`, `psr/event-dispatcher`, `psr/log`, `psr-components/clock` and `psr-components/http-factory`, and declares `psr/http-client-implementation`, so libraries that ask for "any PSR-18 implementation" accept it. With ext-zlib loaded, the client also asks for and decodes gzip and deflate responses.

## Quickstart

Accept any PSR-18 client in an SDK and default to `Client::resilient()`, a `Client` that retries what is safe to retry:

```php
use Psr\Http\Client\ClientInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Factory\HttpFactory;

final readonly class UsersApi
{
    private ClientInterface $client;

    private HttpFactory $http;

    public function __construct(?ClientInterface $client = null)
    {
        $this->client = $client ?? Client::resilient();
        $this->http = new HttpFactory();
    }

    public function find(int $id): array
    {
        $request = $this->http->createRequest('GET', "https://api.example.com/users/{$id}")
            ->withHeader('Accept', 'application/json');
        $response = $this->client->sendRequest($request);

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
```

`Client::sendRequest()` returns every response the server sends, 4xx and 5xx included, and throws only when it gets no usable response.

## Core concepts

### Responses and exceptions

PSR-18 separates a response from a failure: a 404 or a 503 is a response, and your code reads its status. `Client` throws only when there's no response to read: the request can't be sent (`RequestError`), the network failed (`NetworkError`), or the server answered with something that isn't valid HTTP (`ResponseError`). It doesn't change the caller's request object: it reads the body from the start, restores a seekable body's position afterward and adds its own headers to the bytes it writes, not to the request.

A body whose stream reports its size goes out with that `Content-Length`, and one of unknown size, such as a pipe, goes out chunked over HTTP/1.1. A stream that isn't seekable and reports a size of 0 counts as unknown, because pipes in some PSR-7 implementations report 0, and so does a stream that reports a negative size, which no body has. On a GET, HEAD, OPTIONS or TRACE that sets neither `Content-Length` nor `Transfer-Encoding`, such a stream counts as empty instead: the request goes out without a body, and retries and redirects can send it again. A body longer than its `Content-Length`, or than the size its stream reported, throws `RequestError` before the request is complete: the client holds back the body's last bytes until a read confirms that the body has ended, and on finding more it closes the connection over HTTP/1.1, or resets the stream over HTTP/2, so the server never receives a complete request. A file stream with a PHP stream filter attached, such as `zlib.inflate`, reports the file's size rather than what reading it returns, and PHP has no way to list a stream's filters, so give such a body a stream whose `getSize()` returns null. A path that starts with `//` is sent as `(string) $uri` writes it, although PSR-7's `getPath()` and `getRequestTarget()` collapse it to one slash, unless you set the request target yourself.

### Options

```php
new Client(
    connectTimeout: 10,
    timeout: 30,
    redirects: 5,
    tls: new Tls(),
    responseFactory: new HttpFactory(),
    streamFactory: new HttpFactory(),
    maxBodySize: null,
    maxCompressionRatio: 100,
    redirectPolicy: null,
    connectionsPerOrigin: 6,
    http2: Http2::Negotiate,
    credentialHeaders: [],
);
```

`connectTimeout` limits each new connection, TLS handshake included. `timeout` covers the whole call, every redirect included, and is measured on the monotonic clock, so a wall-clock change can't stretch or cut it. Both are seconds and must be greater than 0; `redirects` is the most redirects followed, and 0 returns the first 3xx as it is. `maxBodySize` is the most bytes of response body `Client` stores, counted after decompression; past it, the call throws `ResponseError`, and `null` means no limit. `maxCompressionRatio` limits how much a body the client decompresses may grow: once more than 16 MiB has been decoded, a body larger than that many times the bytes received throws `ResponseError`; it must be at least 1, and `null` means no limit. `connectionsPerOrigin` is the most connections `Client` keeps open to one origin at a time, idle ones included, of either protocol, and must be at least 1. `http2` picks the protocol: `Http2::Negotiate` offers HTTP/2 to `https://` servers during the TLS handshake and uses it when the server picks it, falling back to HTTP/1.1; `Http2::Off` speaks HTTP/1.1 only; `Http2::PriorKnowledge` also speaks HTTP/2 without TLS (h2c) to `http://` servers you know accept it. Over `http://`, `Negotiate` uses HTTP/1.1. Responses read over HTTP/2 report `getProtocolVersion()` `'2'`. A request's own `getProtocolVersion()` doesn't pick the protocol: one that says `'1.0'` goes out as HTTP/1.1, or HTTP/2 when the server speaks it, since RFC 9110 has a client send the highest version it and the server both support. `credentialHeaders` lists more header names, in any case, that carry credentials: they never follow a redirect to another origin, as the next section describes, and over HTTP/2 they go out as never-indexed fields, as the headers the client already treats as credentials do, so no HPACK table along the way keeps them. A name that isn't an HTTP token throws `InvalidOption`. A value out of range throws `InvalidOption`, whose `InvalidOption::$option` names the option.

### Redirects

`Client` follows 301, 302, 303, 307 and 308 responses that carry a `Location`, up to `redirects` times, resolving a relative `Location` against the current URI. A 303, and a 301 or 302 after a POST, become a GET without a body or `Content-*` headers; the others resend the same method and body, and return the 3xx when the body can't be read again.

To get every 3xx back as a response, as HTTPlug clients return it and php-http/client-integration-tests expects, pass `redirects: 0`.

Redirects follow three safety rules:

- A redirect from https to http isn't followed: you get the 3xx.
- `Authorization`, `Cookie`, `Cookie2`, `Proxy-Authorization`, every header whose name contains `key`, `token`, `secret`, `auth`, `session`, `pass`, `pwd`, `signature`, `credential`, `jwt`, `bearer` or `csrf`, every header `credentialHeaders` names, and credentials from the URI go only to the origin, meaning scheme, host and port, of your original request. A `Host` you set is kept on the same origin and recomputed for another one.
- Credentials in a `Location` are ignored.

Name any other header that carries a credential, such as `X-JFrog-Art-Api` or `X-Ovh-Consumer`, in `credentialHeaders`: `new Client(credentialHeaders: ['X-JFrog-Art-Api'])`. The `redact` list of `ObservedClient` and `Client::resilient()` only hides values in logs and doesn't strip anything from a redirect. A 307 or 308 to another origin still resends the method and the body, as RFC 9110 and browsers do, so refuse such a hop with `redirectPolicy` when the body holds secrets.

Redirects are followed by default, as Guzzle, Symfony, and Go do. A redirect can point at a host on the caller's own network, so an SDK that sends requests to URLs its users supply should check each hop with `redirectPolicy`. `Client` calls it for every redirect that passes those rules, with the next request and the 3xx; returning false hands you the 3xx:

```php
$client = new Client(redirectPolicy: static fn(RequestInterface $next, ResponseInterface $redirect): bool => $next->getUri()->getHost() === 'api.example.com');
```

A policy that returns something other than a bool throws `InvalidOption`.

### TLS

`Tls` verifies servers against the system's trusted authorities, or against `Tls::$caFile` and `Tls::$caPath` when you set them, and checks that the certificate names the host. `Tls::$verify` is true unless you build it with `Tls::insecure()`, the only way to turn verification off. The client offers TLS 1.2 and 1.3 and sends the host name for SNI.

### Decompression

When ext-zlib is loaded and the request has neither `Accept-Encoding` nor `Range`, the client sends `Accept-Encoding: gzip, deflate` and decodes the response: the body you read is the decoded one, `Content-Encoding` is removed and `Content-Length` is the decoded length. When you set `Accept-Encoding` yourself, the response comes back exactly as the server sent it. A gzip body made of several members, as concatenated gzip files are, decodes in full, and bytes after the end of the last member, or after the end of a deflate stream, throw `ResponseError`, however the body arrives. A body that doesn't decode throws `ResponseError`, and so does one that decodes to more than `maxCompressionRatio` times its compressed size once past 16 MiB.

### Keep-alive

Each `Client` keeps the connections the server leaves open and reuses them for the next request to the same origin: up to `connectionsPerOrigin` per origin and 64 idle connections in all, each idle for at most 30 seconds. Before reuse, a connection the server has closed is dropped. An HTTP/2 connection carries many requests at once, up to the stream limit the server announces (100 until it does): a request to an origin uses an HTTP/2 connection with a free stream first, then an idle HTTP/1.1 connection, then a new connection while the origin is under `connectionsPerOrigin`, and otherwise waits its turn. While the first connection to an `https://` origin is still connecting, other requests to it wait to learn whether they can share it; if that connection fails, they fail with it. An HTTP/2 connection with no requests on it is idle and follows the same idle rules, and one the server is closing (GOAWAY) takes no new requests and closes after its last. When a reused connection fails before any byte of the response arrives, a GET, HEAD, OPTIONS, TRACE, PUT or DELETE whose body can be read again is sent once more on a new connection; any other request throws. An HTTP/2 server can also say it never processed a request, by refusing its stream (`REFUSED_STREAM`) or by closing the connection (GOAWAY) before reaching it; such a request is sent once more on another connection whatever its method, when its body can be read again, and the retry counts toward `timeout`. Two `Client` objects never share connections.

### Concurrent sending

`Client::concurrently()` sends many requests at once through any PSR-18 client and returns when every one has finished:

```php
$responses = Client::concurrently($client, [
    'user' => $http->createRequest('GET', 'https://api.example.com/user'),
    'orgs' => $http->createRequest('GET', 'https://api.example.com/user/orgs'),
], limit: 10);

$responses->throwIfAnyFailed();
$user = json_decode((string) $responses->responses['user']->getBody(), true, flags: JSON_THROW_ON_ERROR);
```

Pass an array or a generator of requests. A generator is read only as earlier requests finish, so a long list never sits in memory at once. `limit`, from 1 to 512, caps the requests in flight; it defaults to 10.

The `Responses` it returns keeps your keys in your order. Each request lands in `Responses::$responses` or, when the client threw a PSR-18 exception for it, in `Responses::$failures`; one failure never stops the others. `Responses::throwIfAnyFailed()` throws `BatchFailed`, whose message names the first failure and whose `BatchFailed::$failures` holds them all. Any other exception, such as a bug in a listener, stops the batch and is thrown as it is, and the connections of requests still in flight are closed.

Pass the stack you already use. With `Client` at the bottom, every request in the batch runs on one event loop, so their network waits overlap, and `RetryingClient`, `CircuitBreakingClient` and `ObservedClient` behave as they do for one request. Requests to one origin share at most `connectionsPerOrigin` connections; the rest wait their turn, and that wait counts toward `timeout`. Another library's client still gets correct results, one request at a time, unless it suspends Fibers itself, as clients built on an asynchronous event loop do: then `Client::concurrently()` throws `InvalidOption`.

Each request, in a batch or on its own, runs in a Fiber that the event loop keeps for later requests, up to 32 per process. `Fiber::getCurrent()` in a stream factory, a redirect policy or a listener can return the same Fiber for consecutive requests, so don't keep state keyed on it past the request that set it.

### Retrying

`NetworkError::$failure` says what failed and `NetworkError::$sent` whether any byte of the request was written. `NetworkError::$sent` is also false when an HTTP/2 server confirmed it never processed the request and the client couldn't send it again, because its body can't be read again or the second attempt was refused too. `NetworkError::$sent` is always false for `NetworkFailure::Resolve`, `NetworkFailure::Connect` and `NetworkFailure::Tls`: the request never left, so any request is safe to retry. After `NetworkFailure::Timeout` or `NetworkFailure::Closed` with `$sent` true, the server may have acted on the request, so retry only requests that are safe to repeat. `NetworkError::$request` is the request that failed, which after a redirect is the hop's request, not yours.

`RetryingClient` applies those rules for you around any PSR-18 client. `Client` never retries on its own.

`Client::resilient()` builds the usual stack in one call: a `RetryingClient` around an optional `CircuitBreakingClient` around an `ObservedClient` around your client, a new `Client` by default. It leaves out the breaker unless `circuitBreaker` is true, and the `ObservedClient` when you pass neither `dispatcher` nor `logger`. Every attempt is observed, retries included, and every layer shares the clock, dispatcher, and logger:

```php
$client = Client::resilient(retries: 3, maxElapsed: 60, circuitBreaker: true, clock: $clock, dispatcher: $dispatcher, logger: $logger, redact: ['X-Tenant'], randomizer: $randomizer);
```

To configure the `Client` at the bottom, such as with `credentialHeaders` or `timeout`, pass it as `client`: `Client::resilient(new Client(credentialHeaders: ['X-JFrog-Art-Api']), retries: 3)`. For other settings, such as `baseDelay` or `cooldown`, build the stack yourself.

```php
$client = new RetryingClient(new Client(), retries: 3, baseDelay: 0.5, maxDelay: 30, maxElapsed: 60);
```

It retries:

- a network failure before the request left, for any method;
- a network failure after it left, or a 502, 503 or 504, only for a request that's safe to repeat, meaning GET, HEAD, OPTIONS, TRACE, PUT, DELETE, or any request with an `Idempotency-Key` header;
- a 429, for any method, since the server refused it.

A network exception from another PSR-18 client counts as possibly sent. Request errors, response errors, and a body that can't be rewound are never retried, and a seekable body is rewound before each retry. Each wait is a random number of seconds between 0 and `baseDelay` doubled per retry, capped at `maxDelay`. A `Retry-After` replaces it, and a `Retry-After` longer than `maxDelay` returns the response at once. Nothing is retried once the attempts, counted to the millisecond, plus the next wait would pass `maxElapsed` seconds. When the client it wraps is a `CircuitBreakingClient` whose circuit will still be open after the wait, it returns at once instead of waiting for a refusal. If you build the stack yourself, put `RetryingClient` directly around `CircuitBreakingClient` and your own decorators inside or outside the pair, as `Client::resilient()` does. With another decorator between them, a retry waits before it's refused. When the retries run out, you get the last response or the last exception, unchanged.

Waits read the PSR-20 clock you pass as `clock` and sleep through it when it's a `SleepingClock`, so `FakeClock` makes them instant in tests. Pass a seeded `Random\Randomizer` as `randomizer` to fix the jitter. Inside `Client::concurrently()`, a wait holds back only its own request: on `SystemClock`, or on a clock that can't sleep, the other requests run while it waits, and a `FakeClock` still records each request's own wait. A custom `SleepingClock` that blocks for real blocks the whole batch.

### Circuit breaker

`CircuitBreakingClient` stops sending to an origin that keeps failing, so a dead dependency fails fast instead of holding every caller for a full timeout:

```php
$client = new CircuitBreakingClient(new Client(), threshold: 5, cooldown: 30);
```

A failure is a network exception or a 502, 503 or 504 response; any other response resets the count, and other client exceptions leave it as it is. After `threshold` failures in a row, the circuit for that origin opens for `cooldown` seconds, read from the PSR-20 clock you pass as `clock`, and every request to it throws `CircuitOpen` without being sent. After the cooldown, the next request is a trial: a success closes the circuit, a failure opens it again. Each origin, meaning scheme, host and port, has its own circuit. `CircuitBreakingClient::openUntil()` returns when the circuit for a request's origin lets requests through again, or null when it's closed or ready for a trial.

Inside `Client::concurrently()`, only one trial goes out at a time: while it's in flight, other requests to that origin throw `CircuitOpen` with `CircuitOpen::$trial` true and `CircuitOpen::$until` set to when the trial started. `CircuitBreakingClient::openUntil()` returns that same moment, already past, because no one can know when the trial will end; a non-null value means the circuit refuses requests now, and a time in the past means it will decide as soon as the trial answers. `RetryingClient` therefore waits out its usual backoff rather than giving up at once. Outcomes of requests that started before the circuit last opened or closed don't change it, so a slow response from before an outage can't close the circuit again.

Circuits live in memory for the life of the object, so the breaker suits workers, daemons, and CLI tools. Under PHP-FPM every request starts with closed circuits.

### Events and logging

`ObservedClient` wraps any PSR-18 client and reports each request to a PSR-14 dispatcher, a PSR-3 logger, or both:

```php
$client = new ObservedClient(new Client(), dispatcher: $dispatcher, logger: $logger, redact: ['X-Tenant']);
```

| Event | Properties | When |
|---|---|---|
| `RequestSending` | `$request` | before each request |
| `ResponseReceived` | `$request`, `$response`, `$seconds` | after a response, any status |
| `RequestFailed` | `$request`, `$error`, `$seconds` | after a client exception, which is rethrown |
| `RetryScheduled` | `$request`, `$attempt`, `$delay`, `$cause` | before a retry |
| `CircuitOpened` | `$origin`, `$until` | when a circuit opens |
| `CircuitClosed` | `$origin` | when a circuit closes again |

`ResponseReceived::$seconds` and `RequestFailed::$seconds` are measured on the monotonic clock. `RequestFailed::$error` is the exception. `RetryScheduled::$attempt` is the attempt about to be made, 2 for the first retry, `RetryScheduled::$delay` the seconds it waits, and `RetryScheduled::$cause` the response or exception that caused it. `CircuitOpened::$origin` and `CircuitClosed::$origin` name the scheme, host and port, and `CircuitOpened::$until` is when the circuit lets a trial request through.

With a logger, each layer writes these lines:

| Line | Level | Template | Context |
|---|---|---|---|
| `ObservedClient`, before each request | `debug` | `Sending {method} {uri}` | `method`, `uri`, `headers` |
| `ObservedClient`, after a response | `info`, or `warning` for a 5xx | `{method} {uri} returned {status} in {seconds}s` | `method`, `uri`, `status`, `seconds` |
| `ObservedClient`, after a client exception | `warning` | `{method} {uri} failed after {seconds}s: {error}` | `method`, `uri`, `seconds`, `error` |
| `RetryingClient`, before a retry | `info` | `Retrying {method} {uri} in {delay}s, attempt {attempt}, after {reason}` | `method`, `uri`, `attempt`, `delay`, `reason` |
| `CircuitBreakingClient`, when a circuit opens | `warning` | `The circuit for {origin} opened until {until} after repeated failures` | `origin`, `until` |
| `CircuitBreakingClient`, when a circuit closes | `info` | `The circuit for {origin} closed` | `origin` |

`seconds` and `delay` are rounded to the millisecond, `attempt` counts as `RetryScheduled::$attempt` does, `reason` is `status 503` for a response or the failure's `error` for an exception, and `until` is an RFC 3339 time. The context keys are covered by the [versioning promise](https://github.com/psr-components/psr-components/blob/main/VERSIONING.md), but the wording of a template can change in any release, so assert on the context or on the events rather than on the message.

Events carry the real request and response, but logs don't. URIs lose their credentials and fragment, and every query value, or a query piece that has no value, becomes `[redacted]`. A header's value becomes `[redacted]` when it's `Authorization`, `Proxy-Authorization`, `Cookie`, `Set-Cookie`, `Cookie2` or `Set-Cookie2`, when its name contains `key`, `token`, `secret`, `auth`, `session`, `pass`, `pwd`, `signature`, `credential`, `jwt`, `bearer` or `csrf`, or when `redact` names it. `redact` affects only logs: to keep a header from following a redirect to another origin, name it in the `Client` option `credentialHeaders`. Bodies are never logged. A failure's `error` is the exception's message when the exception comes from this package, whose messages leave out credentials, query strings, and fragments. For an exception from another PSR-18 client, it's only the class name: such a message can quote any URL the client touched, a redirect hop's signed URL included, so it isn't logged. `RequestFailed::$error` still carries the exception itself.

### Limits

- DNS lookups block the process, other requests in a batch included, and neither timeout bounds them. Connecting doesn't block, except when the first address of a host fails: `Client` then tries the others with a blocking connect.
- No proxies and no cookie jar.
- Response bodies have no size limit unless you set `maxBodySize`. A body stays in memory up to 2 MiB and moves to a temporary file beyond that. A compressed body can decode to a thousand times its size, so a small response can fill memory or disk; `maxCompressionRatio` stops one that grows past 100 times its compressed size once more than 16 MiB has been decoded, but a body that compresses less is bounded only by `maxBodySize`. Set `maxBodySize` when you fetch URLs other people choose.
- A response is limited to 64 KiB of status line and headers, 200 header fields and 64 KiB of chunked trailers; a server that goes past them gets a `ResponseError`. A chunked body is read as RFC 9112 defines it: a chunk size with whitespace before it, a chunk extension that isn't a token or quoted string, and a trailer line that isn't a valid header field throw `ResponseError`, as a malformed header does. Over HTTP/2 the same limits apply to the decoded header fields, and a compressed header block larger than 64 KiB, or split over more than 32 CONTINUATION frames, closes the connection.
- An HTTP/2 server that sends more than 100 PING, SETTINGS or invalid stream frames in one second, or more DATA than the window `Client` granted, has its connection closed; the requests on it get a `ResponseError`.

### Performance

The benchmarks compare `Client`, alone and inside `Client::resilient()`, with Guzzle 8.8 and Symfony HttpClient 8.2 (both on ext-curl, through their PSR-18 clients) against a local keep-alive server, each reusing one client so connections stay open. The HTTP/2 rows run over TLS against nghttpd from nghttp2; Guzzle asks for HTTP/2 with `'version' => 2.0` and Symfony negotiates it itself. CI fails a change that makes `Client` take more than 1.10 times the faster of Guzzle and Symfony on any row, and reports the resilient column without gating. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, Linux on Apple silicon), on 2026-12-20:

| Operation | psr-components | psr-components, resilient | Guzzle | Symfony |
|---|---|---|---|---|
| GET with a 1 KiB response | 22 μs | 22 μs | 47 μs | 56 μs |
| POST a 64 KiB body | 45 μs | 46 μs | 89 μs | 87 μs |
| GET with a 1 MiB response | 193 μs | 192 μs | 251 μs | 573 μs |
| 20 GETs at once, 1 KiB each | 507 μs | 513 μs | 910 μs | 696 μs |
| GET with a 1 KiB response, HTTP/2 | 76 μs | 79 μs | 103 μs | 109 μs |
| 20 GETs at once, 1 KiB each, HTTP/2 | 552 μs | 558 μs | 1019 μs | 769 μs |

When nothing fails, the decorators cost less than the run-to-run noise. The batch row sends with `Client::concurrently()`, Guzzle's `sendAsync()` and Symfony's own `HttpClient`, each with its default limit per host; with no network latency to overlap, it measures each library's cost per request in a batch.

## Testing

`FakeClient` implements the same `ClientInterface` and answers from definitions instead of the network. It rejects the requests `Client` rejects, with the same `RequestError`, so a test cannot pass with a request the real client would refuse.

```php
use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Message\Response;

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

A pattern is a URI in which `*` matches anything, slashes and query included, optionally after a method; `*` alone matches every request. `FakeClient::respond()` takes a response, a list answered in order with the last repeated, or a closure that receives the request. A list can hold `NetworkFailure` cases too, each thrown as a `NetworkError` in its turn. `FakeClient::fail()` throws `NetworkError` with the failure you name; its `NetworkError::$sent` is false for `NetworkFailure::Resolve`, `NetworkFailure::Connect` and `NetworkFailure::Tls` and true for the others. The first definition that matches answers; a request no definition matches fails the test and lists the definitions.

`FakeClient::sent()` returns every request in order, including ones that failed. `FakeClient::assertSent()`, `FakeClient::assertNotSent()` and `FakeClient::assertNothingSent()` throw `AssertionFailed`, which PHPUnit reports as a failure and counts as an assertion. `FakeClient::reset()` forgets the sent requests and keeps the definitions. An expectation that can never be met, such as an empty pattern, a negative `times` or a match closure that returns something other than a bool, throws `InvalidExpectation`; `InvalidExpectation::$expectation` names the argument.

`FakeClient` runs the same PSR-18 conformance tests as `Client`, and so do the decorators.

Wrap `FakeClient` in the decorators to test retries without waiting. `FakeClock` from [psr-components/clock](https://github.com/psr-components/clock) makes every backoff instant and records it, and a seeded `Random\Randomizer` fixes the jitter:

```php
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Http\Client\Client;
use Random\Engine\Mt19937;
use Random\Randomizer;

$fake = new FakeClient();
$fake->respond('GET https://api.example.com/*', [NetworkFailure::Timeout, new Response(429, ['Retry-After' => '2']), new Response(200)]);
$clock = new FakeClock();

$sdk = new Sdk(Client::resilient($fake, clock: $clock, randomizer: new Randomizer(new Mt19937(1))));
$sdk->find(42);

$fake->assertSent('GET https://api.example.com/*', times: 3);
$clock->assertSlept(2);
```

## Errors

| Exception | Extends | Thrown when | Context |
| --- | --- | --- | --- |
| `RequestError` | `RuntimeException`, `Psr\Http\Client\RequestExceptionInterface` | the request can't be sent: an invalid method or request target, no scheme or host, a scheme other than http or https, a header with a line break, both `Content-Length` and `Transfer-Encoding`, a `Transfer-Encoding` other than `chunked` over HTTP/2, or a body whose length differs from its `Content-Length` or from the size its stream reported | `RequestError::$request`, also returned by `RequestError::getRequest()`, and `RequestError::$reason` |
| `NetworkError` | `RuntimeException`, `Psr\Http\Client\NetworkExceptionInterface` | no response arrived, because of a DNS, connect or TLS failure, the overall timeout, or an early close | `NetworkError::$request`, `NetworkError::getRequest()`, `NetworkError::$failure`, `NetworkError::$sent`, `NetworkError::$reason` |
| `ResponseError` | `RuntimeException`, `Psr\Http\Client\ClientExceptionInterface` | the response is malformed or breaks a limit, is a 101 Switching Protocols, or doesn't decompress | `ResponseError::$request`, also returned by `ResponseError::getRequest()`, and `ResponseError::$reason` |
| `CircuitOpen` | `RuntimeException`, `Psr\Http\Client\NetworkExceptionInterface` | `CircuitBreakingClient` refused to send a request because the circuit for its origin is open, or a trial request to it is in flight | `CircuitOpen::$request`, `CircuitOpen::getRequest()`, `CircuitOpen::$origin`, `CircuitOpen::$until`, `CircuitOpen::$trial` |
| `BatchFailed` | `RuntimeException`, `Psr\Http\Client\ClientExceptionInterface` | `Responses::throwIfAnyFailed()` found failed requests | `BatchFailed::$failures`, keyed like the requests, and `BatchFailed::$total`, the number of requests in the batch |
| `InvalidOption` | `InvalidArgumentException` | an option of `Client` or a decorator is out of range or, like a `credentialHeaders` name that isn't a token, malformed, a `Tls` CA file or directory doesn't exist, or `Client::concurrently()` got an item that isn't a request, a key twice, or a client that suspends Fibers itself | `InvalidOption::$option`, `InvalidOption::$reason` |
| `InvalidExpectation` | `InvalidArgumentException` | a `FakeClient` definition or assertion can never be met | `InvalidExpectation::$expectation`: `pattern`, `times`, `response` or `match` |
| `AssertionFailed` | `AssertionError` | a `FakeClient` assertion fails, or a request matches no definition | the message lists the sent requests or the definitions |

The first six live in `PsrComponents\Http\Client\Exceptions`; `InvalidExpectation` and `AssertionFailed` live in `PsrComponents\Http\Client\Testing`. `Client` messages name the request by method and URI without credentials, query string or fragment, so they're safe to log, and end with what to try next. The package throws the exceptions in `PsrComponents\Http\Client\Exceptions` itself, so their constructors are marked `@internal` and aren't part of the public API, except `NetworkError`'s, which a PSR-18 client of your own can throw as `new NetworkError($request, NetworkFailure::Timeout, sent: true, reason: 'upstream timed out')`.

## Next steps

- Read the [PSR-18 specification](https://www.php-fig.org/psr/psr-18/) for the full interface contract.
- Build requests with [psr-components/http-factory](https://github.com/psr-components/http-factory).
- Test retries and circuit breakers with the `FakeClock` from [psr-components/clock](https://github.com/psr-components/clock), and check events and logs with [psr-components/event-dispatcher](https://github.com/psr-components/event-dispatcher) and [psr-components/log](https://github.com/psr-components/log).
- Read the [psr-components overview](https://github.com/psr-components/psr-components) for the rest of the suite.
- Read the [changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) for what each release changed.
- Report problems or ask questions in the [monorepo issue tracker](https://github.com/psr-components/psr-components/issues), and report a security vulnerability privately as the [security policy](https://github.com/psr-components/psr-components/security/policy) describes.

---

Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE), at your option.
