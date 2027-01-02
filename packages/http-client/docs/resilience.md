# Retries and circuit breaking

`Client` sends each request once. The decorators in this package add retries, a circuit breaker, events and logs around any PSR-18 client.

## Building the stack

`Client::resilient()` builds a `RetryingClient` around an optional `CircuitBreakingClient` around an optional `ObservedClient` around your client, a new `Client` by default. `circuitBreaker: true` adds the breaker, and a `dispatcher` or a `logger` adds the `ObservedClient`. Every layer shares the clock, dispatcher and logger, and every attempt is observed.

```php
$client = Client::resilient(new Client(credentialHeaders: ['X-Api-Token']), retries: 3, maxElapsed: 60, circuitBreaker: true, dispatcher: $dispatcher, logger: $logger);
```

For `baseDelay`, `maxDelay`, `threshold` or `cooldown`, build the stack yourself. Keep `RetryingClient` directly around `CircuitBreakingClient`, so a retry gives up at once when the circuit will still be open:

```php
$client = new RetryingClient(
    new CircuitBreakingClient(new ObservedClient(new Client(), logger: $logger), threshold: 5, cooldown: 30),
    retries: 3,
    baseDelay: 0.5,
    maxDelay: 30,
    maxElapsed: 60,
);
```

## What is retried

`RetryingClient` retries:

- a network failure before any byte of the request was sent, for any method;
- a network failure after it was sent, or a 502, 503 or 504, only for GET, HEAD, OPTIONS, TRACE, PUT, DELETE or a request with an `Idempotency-Key` header;
- a 429, for any method.

It never retries a request error, a response error or a body that can't be rewound.

`NetworkError::$sent` says whether any byte of the request may have left:

- It is always false for `NetworkFailure::Resolve`, `Connect` and `Tls`.
- On a plain connection, a request lost before the connection takes its first byte is unsent, as when the server closed an idle kept-alive connection.
- Over TLS, a lost connection may have sent up to 16,384 bytes without counting them. A request whose first byte is among them counts as sent.
- A timeout while the request is being written counts as sent. So does an HTTP/2 request whose timeout passes after its frames were queued.
- A network exception from another PSR-18 client counts as sent.

Each wait is random, between 0 and `baseDelay` doubled per retry, capped at `maxDelay`. A `Retry-After` header replaces it, and one longer than `maxDelay` returns the response at once. No retry starts once the time spent plus the next wait would pass `maxElapsed`. When the retries run out, you get the last response or exception unchanged.

## Circuit breaker

`CircuitBreakingClient` counts network exceptions and 502, 503 and 504 responses per origin (scheme, host and port). Any other response resets the count. After `threshold` failures in a row, the circuit opens for `cooldown` seconds, and every request to that origin throws `CircuitOpen` without being sent. The next request after the cooldown is a trial: a success closes the circuit and a failure opens it again. Inside `Client::concurrently()`, only one trial runs at a time, and other requests throw `CircuitOpen` with `CircuitOpen::$trial` true.

Circuits live in memory for the life of the object. Under PHP-FPM, every request starts with closed circuits, so the breaker suits long-running workers and CLI tools.

## Events and logs

All events live in `PsrComponents\Http\Client\Events` and carry the real request and response:

- `ObservedClient` dispatches `RequestSending`, `ResponseReceived` and `RequestFailed`.
- `RetryingClient` dispatches `RetryScheduled`.
- `CircuitBreakingClient` dispatches `CircuitOpened` and `CircuitClosed`.

Logs drop URI credentials and fragments, replace every query value with `[redacted]` and never hold a body. They hide the values of `Authorization`, `Cookie`, `Set-Cookie`, headers whose names contain words such as `key`, `token` or `secret`, and headers you list in `redact`. `redact` affects only logs: to keep a header from following a redirect to another origin, name it in the `Client` option `credentialHeaders`. Assert on log context or events, not on message wording, which can change in any release.

## Testing

Wrap `FakeClient` in the decorators. `FakeClock` from [psr-components/clock](https://github.com/psr-components/clock) makes every wait instant and records it, and a seeded `Random\Randomizer` fixes the jitter:

```php
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Message\Response;
use Random\Engine\Mt19937;
use Random\Randomizer;

$fake = new FakeClient();
$fake->respond('GET https://api.example.com/*', [NetworkFailure::Timeout, new Response(429, ['Retry-After' => '2']), new Response(200)]);
$clock = new FakeClock();

$client = Client::resilient($fake, clock: $clock, randomizer: new Randomizer(new Mt19937(1)));
(new UsersApi($client))->find(42);

$fake->assertSent('GET https://api.example.com/*', times: 3);
$clock->assertSlept(2);
```
