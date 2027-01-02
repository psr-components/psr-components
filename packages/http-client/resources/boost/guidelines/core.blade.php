@verbatim
## psr-components/http-client

**A PSR-18 client for PHP 8.5 that speaks HTTP/1.1, HTTP/2, and HTTP/3 without ext-curl.** It keeps connections alive, follows redirects without leaking credentials, sends requests concurrently, and retries only what is safe to retry.

### Quickstart

<code-snippet name="Quickstart" lang="php">
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Factory\HttpFactory;

$client = new Client();
$factory = new HttpFactory();

$request = $factory->createRequest('GET', 'https://api.example.com/users/42')
    ->withHeader('Accept', 'application/json');

$user = json_decode((string) $client->sendRequest($request)->getBody(), true, flags: JSON_THROW_ON_ERROR);
</code-snippet>

`sendRequest()` returns every response, 4xx and 5xx included, and throws only when no usable response arrives.

### Usage

#### Options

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
| `resolver`          | one `Resolver::system()` for the process   | Any `ResolverInterface` of [psr-components/dns](https://github.com/psr-components/dns), such as `new Resolver(servers: ['1.1.1.1'])` or a `FakeResolver`. On Windows, the [default differs](https://github.com/psr-components/psr-components/blob/main/packages/http-client/docs/connections.md#lookups-on-windows).            |

- With ext-zlib loaded, the client asks for gzip and deflate and returns the decoded body, unless you set `Accept-Encoding` or `Range` yourself.
- There is no proxy support and no cookie jar.
- [Connections](https://github.com/psr-components/psr-components/blob/main/packages/http-client/docs/connections.md) says how the client opens a connection, which [hosts](https://github.com/psr-components/psr-components/blob/main/packages/http-client/docs/connections.md#hosts) and ports it accepts, and its [limits](https://github.com/psr-components/psr-components/blob/main/packages/http-client/docs/connections.md#limits).

#### Retries

`Client` never retries on its own. `Client::resilient()` adds retries and, optionally, a circuit breaker, PSR-14 events and PSR-3 logs:

<code-snippet name="Retries" lang="php">
$client = Client::resilient(new Client(timeout: 10), retries: 3, circuitBreaker: true, logger: $logger);
</code-snippet>

[Retries and circuit breaking](https://github.com/psr-components/psr-components/blob/main/packages/http-client/docs/resilience.md) explains which requests are retried, when the circuit opens and how to test both.

#### Concurrent requests

`Client::concurrently()` sends many requests through any PSR-18 client, overlapping their network waits when `Client` is at the bottom of the stack:

<code-snippet name="Concurrent requests" lang="php">
$responses = Client::concurrently($client, [
    'user' => $factory->createRequest('GET', 'https://api.example.com/user'),
    'orgs' => $factory->createRequest('GET', 'https://api.example.com/user/orgs'),
], limit: 10);

$responses->throwIfAnyFailed();
$user = $responses->responses['user'];
</code-snippet>

One failure never stops the others: it lands in `$responses->failures` under the request's key.

Inside a task of [psr-components/async](https://github.com/psr-components/async), a plain `sendRequest()` suspends only that task. Canceling the task, or a timeout of a scope around it, ends the request at its next wait and frees its connection. [Concurrent requests](https://github.com/psr-components/psr-components/blob/main/packages/http-client/docs/concurrency.md) covers batches of generators, tasks, and runtimes.

#### HTTP/3

<code-snippet name="HTTP/3" lang="php">
use PsrComponents\Http\Client\{Client, Http3};

$client = new Client(http3: Http3::Negotiate);
</code-snippet>

An origin moves to HTTP/3 once it advertises it, and falls back to TCP when QUIC fails. QUIC runs in PHP and needs only ext-openssl. With the optional `psr_http` extension, HTTP/3 is faster than over libcurl. Without it, HTTP/3 is slower.

No third party has audited the HTTP/3 code. [HTTP/3](https://github.com/psr-components/psr-components/blob/main/packages/http-client/docs/http3.md) has the details and the [limits of this version](https://github.com/psr-components/psr-components/blob/main/packages/http-client/docs/http3.md#limits-of-this-version).

### Testing

<code-snippet name="Testing with FakeClient" lang="php">
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Message\Response;

$client = new FakeClient();
$client->respond('GET https://api.example.com/users/*', new Response(200, [], '{"id":42}'));
$client->respond('POST https://api.example.com/users', [new Response(503), new Response(201)]);
$client->fail('https://api.example.com/health', NetworkFailure::Timeout);

(new UsersApi($client))->create('Ada');

$client->assertSent('POST https://api.example.com/users', times: 1);
</code-snippet>

`assertSent()`, `assertNotSent()` and `assertNothingSent()` throw `AssertionFailed`, and so does a request that no definition matches.

### Best practices

- Type your code against `Psr\Http\Client\ClientInterface` rather than psr-components classes, so any PSR-18 implementation can replace this one.
- In tests, use `PsrComponents\Http\Client\Testing\FakeClient` instead of a mock, and check what your code did with its `assert*()` methods.
- Catch the specific exceptions in `PsrComponents\Http\Client\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
