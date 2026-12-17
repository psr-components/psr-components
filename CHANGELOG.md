# Changelog

All notable changes to psr-components are recorded here. Every package shares one version number. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## Unreleased

### Added

- `psr-components/http-message`: `readonly` `Request`, `Response`, `ServerRequest` and `Uri`, with `#[\NoDiscard]` on every `with` method; `Stream`, which keeps string bodies as strings until written; `UploadedFile`; and `ServerRequest::fromGlobals()`, which ignores `X-Forwarded-*` headers. Header names and values are validated per RFC 9110, rejecting line breaks and NUL bytes, and `Uri` parses with PHP 8.5's native RFC 3986 parser. Exceptions: `InvalidHeader`, `InvalidUri`, `InvalidMethod`, `InvalidRequestTarget`, `InvalidProtocolVersion`, `InvalidStatusCode`, `InvalidReasonPhrase`, `InvalidStream`, `StreamFailed`, `InvalidParsedBody`, `InvalidUploadedFile` and `UploadedFileMoveFailed`.
- `composer bench`, which benchmarks http-message against nyholm/psr7 and guzzlehttp/psr7 and fails when psr-components takes more than 1.10 times nyholm's time.

## 0.1.0 - 2026-12-17

### Added

- `psr-components/clock`: `SystemClock`, the `SleepingClock` interface, and `FakeClock` with `advance()`, `set()`, recorded sleeps and the `assertSlept()`, `assertNotSlept()` and `assertNeverSlept()` assertions. Exceptions: `InvalidDuration`, `InvalidTime`, `InvalidTimezone` and `InvalidExpectation`.
