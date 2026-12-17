# Changelog

All notable changes to psr-components are recorded here. Every package shares one version number. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## Unreleased

### Added

- `psr-components/http-client`: `CircuitBreakingClient::openUntil()`, which says until when a request's origin is refused.

### Fixed

- `psr-components/http-client`: `RetryingClient` no longer waits for a retry that a `CircuitBreakingClient` it wraps will refuse; it returns the last outcome at once.
- `psr-components/http-client`: `RetryingClient` counts attempt time to the millisecond, so delays that add up to exactly `maxElapsed` are no longer dropped.
- `psr-components/http-client`: `Client::resilient()` validates `redact` even without a dispatcher or logger.
- `psr-components/http-client`: logs redact a query piece that has no value, such as `?sk_live_x`, since it can be a credential.

### Added

- `psr-components/http-client`: `RetryingClient`, which retries network failures, 429 responses and gateway errors with full-jitter exponential backoff, honours `Retry-After`, caps the whole call with `maxElapsed`, and never repeats a request that may have reached the server unless it's safe to repeat; `CircuitBreakingClient`, a per-origin circuit breaker that throws the new `CircuitOpen`; `ObservedClient`, which dispatches the PSR-14 events `RequestSending`, `ResponseReceived`, `RequestFailed`, `RetryScheduled`, `CircuitOpened` and `CircuitClosed` and logs to PSR-3 with credentials redacted from URIs and headers and the messages of other clients' exceptions withheld; and `Client::resilient()`, which stacks them. All of them wrap any PSR-18 client and wait on a PSR-20 clock, so `FakeClock` makes them instant in tests. `Client` gains the `maxBodySize` and `redirectPolicy` options, and `FakeClient` lists can hold `NetworkFailure` cases.
- `psr-components/http-client`: a `RequestError` for a request target with a space or control character gives the byte offset instead of quoting the target, which could hold credentials or a query string.
- `psr-components/http-client` now requires `psr/clock`, `psr/event-dispatcher`, `psr/log` and `psr-components/clock`.

## 0.6.0 - 2026-12-17

### Added

- `psr-components/http-client`: `Client`, a PSR-18 client speaking HTTP/1.1 over native sockets and TLS, with connect and overall timeouts on the monotonic clock, redirects that never downgrade to http or carry credentials to another origin, gzip and deflate decoding, keep-alive connection reuse, and a response parser with limits against hostile servers; `Tls`; the `NetworkFailure` enum; and `Testing\FakeClient`, which answers from URI patterns, simulates network failures, and asserts on sent requests. Exceptions: `RequestError`, `NetworkError`, `ResponseError`, `InvalidOption`, `Testing\InvalidExpectation` and `Testing\AssertionFailed`.
- The benchmarks compare `Client` with Guzzle and Symfony HttpClient; CI reports those results without gating on them.

### Changed

- `psr-components/clock`, `psr-components/http-message`, `psr-components/http-factory`, `psr-components/log` and `psr-components/event-dispatcher` have no changes; they move to 0.6.0 because every package shares one version.

## 0.5.0 - 2026-12-17

### Added

- `psr-components/event-dispatcher`: `EventDispatcher` and `ListenerProvider`, which matches listeners by class, parent class, or interface, orders them by priority, then registration, and registers closures by their parameter type, any callable for a named class, and attributed methods through `subscribe()` and the `Listener` attribute; `NullEventDispatcher`; and `Testing\FakeEventDispatcher`, which records events, optionally runs a provider's listeners, and asserts by class, closure, and count. Exceptions: `InvalidListener`, `Testing\InvalidExpectation` and `Testing\AssertionFailed`.
- The benchmarks compare `EventDispatcher` with symfony/event-dispatcher; CI reports those results without gating on them.

### Changed

- `psr-components/clock`, `psr-components/http-message`, `psr-components/http-factory` and `psr-components/log` have no changes; they move to 0.5.0 because every package shares one version.

## 0.4.0 - 2026-12-17

### Added

- `psr-components/log`: `Logger`, which writes line or JSON records to a stream with clock-driven timestamps, escapes control characters in line output and never fails on a write or on context JSON can't hold; `NullLogger`; the `LogLevel` and `Format` enums; and `Testing\FakeLogger`, whose assertions match on level, message template or closure, with an optional count. Exceptions: `InvalidLogLevel`, `StreamNotOpened`, `Testing\InvalidExpectation` and `Testing\AssertionFailed`.
- The benchmarks compare `Logger` with monolog; CI reports those results without gating on them.

### Changed

- `psr-components/clock`, `psr-components/http-message` and `psr-components/http-factory` have no changes; they move to 0.4.0 because every package shares one version.

## 0.3.0 - 2026-12-17

### Added

- `psr-components/http-factory`: `HttpFactory`, one stateless class implementing all six PSR-17 factory interfaces over http-message. `createStreamFromFile()` validates the mode, refuses directories and reports a failed `fopen()` as an exception instead of a warning. Exceptions: `InvalidUriType`, `InvalidResource`, `InvalidFileMode` and `FileNotOpened`.

### Changed

- `psr-components/clock` and `psr-components/http-message` have no changes; they move to 0.3.0 because every package shares one version.

## 0.2.0 - 2026-12-17

### Added

- `psr-components/http-message`: immutable `Request`, `Response`, `ServerRequest` and `Uri`, with `#[\NoDiscard]` on every `with` method; `Stream`, which keeps string bodies as strings until written; `UploadedFile`; and `ServerRequest::fromGlobals()`, which ignores `X-Forwarded-*` headers. Header names and values are validated per RFC 9110, rejecting line breaks and NUL bytes, and `Uri` parses with PHP 8.5's native RFC 3986 parser. Exceptions: `InvalidHeader`, `InvalidUri`, `InvalidMethod`, `InvalidRequestTarget`, `InvalidProtocolVersion`, `InvalidStatusCode`, `InvalidReasonPhrase`, `InvalidStream`, `StreamFailed`, `InvalidParsedBody`, `InvalidUploadedFile` and `UploadedFileMoveFailed`.
- `composer bench`, `composer bench:linux` and `composer bench:linux:jit`, which benchmark http-message against nyholm/psr7 and guzzlehttp/psr7. CI gates on `bench:linux`, in a pinned `php:8.5-cli` image with the JIT off, and fails when psr-components takes more than 1.10 times nyholm's time on any operation.

### Changed

- `psr-components/clock` has no changes; it moves to 0.2.0 because every package shares one version.

## 0.1.0 - 2026-12-17

### Added

- `psr-components/clock`: `SystemClock`, the `SleepingClock` interface, and `FakeClock` with `advance()`, `set()`, recorded sleeps and the `assertSlept()`, `assertNotSlept()` and `assertNeverSlept()` assertions. Exceptions: `InvalidDuration`, `InvalidTime`, `InvalidTimezone` and `InvalidExpectation`.
