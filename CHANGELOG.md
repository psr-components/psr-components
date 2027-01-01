# Changelog

All notable changes to psr-components. Every package shares one version, so a release lists only the packages it changes. The format is [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and from 1.0.0 the suite follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html) as [VERSIONING.md](VERSIONING.md) describes.

## [Unreleased]

### Added

- `async`: new package, a Fiber runtime with structured concurrency and no extension to install. Tasks run in scopes (`Scope::open()`, `all()`, `race()`, `shield()`) with timeouts and cancellation, `Channel`, `Condition` and `Semaphore` coordinate them, and `Io::readable()` and `Io::writable()` wait on streams. Time comes from a PSR-20 clock, so `FakeClock` runs sleeps and timeouts on virtual time.
- `async`: sockets whose waits suspend only the calling task: `Tcp`, which connects to a list of addresses as RFC 8305 describes, `Unix`, `Udp`, TLS 1.2 and 1.3 as client and server (`TlsClient` and `TlsServer`, which need ext-openssl), `Signals` (which needs ext-pcntl) and the in-memory `Testing\Loopback`. [Sockets](packages/async/docs/sockets.md) states the limits.
- `dns`: new package, a resolver that never blocks the process. Inside an `async` task, a lookup suspends only that task. `Resolver::system()` asks mDNSResponder on macOS and systemd-resolved on Linux, or else its own client, configured from `/etc/resolv.conf` and the hosts file; `new Resolver(servers: [...])` asks only the servers given. `resolve()` returns addresses in the order to try them, `query()` records of any type and `reverse()` host names. Answers are cached for their TTL, in memory and in a PSR-16 cache when one is given. `Testing\FakeResolver` answers in tests. The package's interfaces are a candidate for a PSR.
- `ext-http`: new optional extension, `psr_http`, which runs QUIC in C on a bundled ngtcp2. `http-client` uses it for HTTP/3 whenever it is loaded. Install it with `pie install psr-components/ext-http` on Linux or macOS, for PHP 8.5 or 8.6 with OpenSSL 3.5 or newer.
- `http-client`: the `http3` option adds HTTP/3. `Http3::Off` is the default, `Http3::Negotiate` uses HTTP/3 once an origin advertises `h3` in `Alt-Svc` and falls back to TCP when QUIC fails, and `Http3::Only` sends every `https://` request over it. QUIC is written in PHP and needs only ext-openssl. The `altSvc` option takes a PSR-16 cache, so processes share what origins advertise. [HTTP/3](packages/http-client/docs/http3.md) has the details.
- `http-client`: the `resolver` option takes any `ResolverInterface` of `dns`, by default a shared `Resolver::system()`.
- `http-client`: the `credentialHeaders` option names more headers that a redirect to another origin drops and HPACK never indexes.
- `http-client`: the `maxCompressionRatio` option, 100 by default, throws `ResponseError` for a body that has decompressed past 16 MiB and past that many times the bytes received. `null` lifts the limit.
- `http-client`: an IPv6 host can carry a zone, as in `[fe80::1%25en0]`.
- `container`: `writePlans()` takes a class name and writes the plans as that class, for Composer's autoloader and `opcache.preload`, and `new Container(plansClass: ...)` builds from it. A plans class skips the plan file's ownership checks, so it is only as safe as the directory it's deployed to.
- `container`: `Autowire::of()` builds a class other than the key's.
- `cache`: `Cache::putMany()` stores several values in one write, and none when any can't be serialized.
- `cache`: `FakeCache::invalidated()` returns the invalidated tags.
- `clock`: the `VirtualClock` interface marks a clock whose time is virtual and adds `advance()` and `record()`. `FakeClock` implements it and gains `reset()`, which forgets the recorded sleeps.
- `simple-cache`: `FakeSimpleCache::deleted()` and `cleared()` return the deleted keys and the number of clears.

### Changed

[UPGRADE.md](UPGRADE.md) shows the code change each rename and signature change needs.

- Every package: exception constructors are `@internal`, except `NetworkError`'s and `InvalidDuration`'s, and so is every class in an `Internal` namespace. Exceptions expose their explanation as `$reason`, and their messages escape control characters in what they quote.
- Every fake: a match closure that returns anything but a bool throws `Testing\InvalidExpectation`, which takes `(string $expectation, string $message)`.
- `cache`: `Testing\Saved` → `Testing\Cached`, `FakeCache::saved()` → `cached()`, `CacheItem::$expiration` → `$expiresAt` and `ValueComputed::$duration` → `$seconds`. Match closures receive the `Cached` record, `assertNotCached()` takes the same match as `assertCached()`, `CacheWriteFailed::$operation` is the enum `Events\Operation`, and `Cache::get()` takes a `Closure`.
- `cache`: `ApcuPool` writes shorter records. It still reads the records 0.11 wrote, but 0.11 reads the new ones as misses, so a rollback starts with a cold cache.
- `clock`: `FakeClock::$sleeps` → `slept()` and `assertNeverSlept()` → `assertNothingSlept()`. `InvalidDuration::$operation` is the new enum `Operation`, `Scheduler::sleep()` takes `float|int`, and `Waiting` can't be instantiated.
- `clock`: `Waiting::wait()` treats only a `VirtualClock` as virtual time, so a `SleepingClock` that wraps `SystemClock` no longer blocks every fiber in a batch.
- `container`: the plan file is generated PHP code. A plan file that 0.11 wrote throws `PlanFileNotReadable`, and 0.11 can't read the new ones, so run `writePlans()` again after upgrading or rolling back.
- `container`: `PlanFileUnreadable` → `PlanFileNotReadable`. `InvalidDefinition` extends `InvalidArgumentException`, `NotFound` takes no advice argument, `Autowire` takes only constructor arguments, `Container` is no longer `readonly`, and `with()` and `scope()` carry `#[\NoDiscard]`.
- `event-dispatcher`: `ListenerProvider::listenTo()` takes a `Closure`, like `listen()`, and a provider made without its constructor throws an `Error` when used.
- `http-client`: the client runs on `async` and resolves hosts through `dns`; Composer installs both, and `psr/simple-cache`, with it. Inside an `async` task a request suspends only that task, and canceling the task ends the request. A connect tries every address of a host as RFC 8305 describes, and `connectTimeout` covers the lookup as well as the connect and the TLS handshake. On PHP 8.6, except on Windows, connections have no descriptor limit; elsewhere a socket numbered 1,024 or higher fails at once with `NetworkError` instead of timing out.
- `http-client`: `events` → `dispatcher` and `random` → `randomizer` in `RetryingClient`, `CircuitBreakingClient`, `ObservedClient` and `Client::resilient()`, where `clock` and `randomizer` no longer accept `null`. `CircuitBreakingClient`'s `failures` → `threshold`, `RetryScheduled::$reason` → `$cause`, and `BatchFailed::$total` holds the size of the batch.
- `http-client`: the client offers TLS 1.2 only with ECDHE and AEAD suites. `new Tls(legacy: true)` reaches the servers that offer nothing else.
- `http-client`: a host that is neither a name nor an address written in full is refused as `NetworkFailure::Resolve`: one whose last label is a number, such as `127.1` or `0x7f.0.0.1`, one outside ASCII, which `idn_to_ascii()` converts, one with a control character or a space, and brackets around anything but an IPv6 address. A port outside 1 to 65535 fails as `NetworkFailure::Connect`.
- `http-client`: a request whose header fields exceed the limit the server announces throws `RequestError` before anything is sent.
- `http-factory`: `HttpFactory` is a `readonly` class.
- `http-handlers`: `Pipeline::pipe()` carries `#[\NoDiscard]`.
- `http-message`: `ServerRequest`'s constructor takes `($method, $uri, $headers, $body, $protocolVersion, $serverParams)`, as nyholm/psr7 and guzzlehttp/psr7 do. The server params were third.
- `http-message`: `InvalidReasonPhrase::$reason` → `$phrase`.
- `link`: `UnserializableLink` → `LinkNotWritable`. `InvalidLink` takes the attribute before the reason, `Links::getIterator()` declares `Iterator`, and the withers and `Links::addTo()` carry `#[\NoDiscard]`.
- `log`: `Testing\LogRecord` → `Testing\Logged` and `FakeLogger::records()` → `logged()`. `Logger` throws the new `InvalidStream` for what is neither a path nor an open stream, and takes its minimum level as a `LogLevel` or a PSR-3 string. `NullLogger` is a `readonly` class.
- `simple-cache`: `FakeSimpleCache` match closures receive the `Written` record, `assertNotWritten()` takes the same match as `assertWritten()`, `InvalidKey` takes no advice argument, and `getMultiple()` declares `iterable`.
- `cache`, `clock`, `container`, `event-dispatcher`, `http-client`, `http-factory`, `http-message`, `link` and `simple-cache` are faster; [benchmarks](docs/benchmarks.md) has the numbers. CI fails a change that takes more than 1.10 times the fastest competitor's time on a gated benchmark of any package.

### Removed

- `http-client`: `NetworkFailure::sent()`. Read `NetworkError::$sent` instead.

### Fixed

- `cache`: `getItems()`, `deleteItems()` and `fetchMany()` throw `InvalidKey` for a key that isn't a string, instead of a `TypeError`.
- `cache`: `save()` and `saveDeferred()` return `false` for an item from another PSR-6 pool, instead of storing it with the pool's default lifetime.
- `clock`: `FakeClock::advance()` throws `InvalidDuration` for a backwards `DateInterval` small enough to round to zero, which it accepted.
- `http-client`: `NetworkError::$sent` is `false` only when none of the request's bytes can have left. A timed-out HTTP/2 request whose frames were still queued was reported unsent.
- `http-client`: a request waiting on a connection that breaks while another request writes to it fails at once, instead of at its own timeout.
- `http-client`: an HTTP/1.1 body that ends when the connection closes throws `NetworkError` on a connection reset, instead of returning cut short.
- `http-client`: chunked decoding takes linear time and follows RFC 9112, throwing `ResponseError` for a malformed chunk size, chunk extension, or trailer.
- `http-client`: a gzip response of several members decodes in full, and bytes after the compressed stream throw `ResponseError`.
- `http-client`: a request body of unknown size, such as a pipe, goes out chunked, instead of as `Content-Length: 0` or `-1`, and a retry or redirect doesn't resend it.
- `http-client`: a body longer than its `Content-Length`, or than the size its stream reported, throws `RequestError` before the request is complete, so the server never takes the truncated body for a whole request.
- `http-client`: a path that starts with `//` is sent as written.
- `http-client`: an HTTP/2 connection no longer keeps the bodies of its last 100 responses.
- `http-client`: when more than 64 connections sit idle, the pool closes the one idle longest. It could close a newer one.
- `http-client`: a response header whose name is digits, such as `123`, is returned instead of throwing `ResponseError`, and an error from a response factory that isn't an `InvalidArgumentException` leaves `sendRequest()` unchanged.
- `http-client`: a `:status` that ends in a line feed throws `ResponseError`, and a `Retry-After` with a control character around its number is ignored.
- `http-message`: `Stream::getSize()` returns `null` for a pipe, a socket, or any other stream of unknown length. It returned 0 or the buffered byte count.
- `http-message`: a stream whose resource other code closed reports itself as not readable, writable, or seekable.
- `http-message`: an `http`, `https`, `ws` or `wss` URI with `//` but no host, such as `https:///v1`, throws `InvalidUri`.
- `http-message`: `ServerRequest::fromGlobals()` leaves out a header it can't hold, instead of throwing `InvalidHeader`.

### Security

- `container`: `new Container(plans: ...)` throws `PlanFileNotReadable` for a plan file that another local user could have written or replaced. The file and every directory on its path must belong to the user PHP runs as or to root, and only a sticky directory such as `/tmp` may be writable by anyone else. `writePlans()` narrows the file's mode by the umask, and a relative path is read from the current directory, not through `include_path`.
- `http-client`: a redirect to another origin drops every header whose name contains `key`, `token`, `secret`, `auth`, `session`, `pass`, `pwd`, `signature`, `credential`, `jwt`, `bearer` or `csrf`, and `Cookie2`. It dropped only `Authorization`, `Cookie` and `Proxy-Authorization`.
- `http-handlers`: `Emitter::emit()` throws `InvalidResponse`, before it sends anything, for a header name that isn't an HTTP token, a reason phrase with a control character, and a header named `Status`. Each changed the response the client received.
- `http-message`: `Request`, `ServerRequest`, `Response`, `Uri` and `UploadedFile` check what they unserialize as their constructors do, and an `UploadedFile` that stands for a file on disk can't be serialized, so a crafted payload can't name a path such as `/etc/passwd`. A payload that 0.11 serialized throws, so clear caches that hold serialized messages.

## [0.11.0] - 2026-12-19

### Added

- `container`: first release. `Container` implements PSR-11 and autowires classes from their constructors, with aliases, factories, instances and `Autowire` arguments as definitions. Services are shared by default, `#[Scoped]` services live for one `scope()`, and `#[Lazy]` services are native lazy objects. `writePlans()` replaces reflection in production, `verify()` checks the whole graph, and `Testing\FakeContainer` records lookups.
- `http-handlers`: first release. `Pipeline` implements PSR-15 and runs middleware objects, closures and container IDs resolved only when a request reaches them, then a fallback. `Emitter` sends a response through the SAPI and streams its body. `Testing\FakeHandler` records requests.
- `link`: first release. `Link` and `Links` implement PSR-13 and refuse any value a `Link` header can't carry. `Links::from()` reads the header as RFC 8288 describes, skipping what it can't read, and `Links::addTo()` writes it back.
- `all`: first release, a metapackage that requires every package in the suite at the same minor version.

## [0.10.0] - 2026-12-18

### Added

- `cache`: first release. The PSR-6 pools `MemoryPool`, `FilesystemPool` and `ApcuPool` implement `Cache`, which adds `get()`, computing a missing value once per key across processes and recomputing it early before expiry, tags with `invalidateTags()`, and `fetch()`, `fetchMany()` and `put()`, which read and write values without building items. `Testing\FakeCache` records saves and invalidations.
- `simple-cache`: first release. `SimpleCache` implements PSR-16 over any PSR-6 pool, by default a `MemoryPool` of 1000 entries. `Testing\FakeSimpleCache` records writes, deletes, and clears.
- `clock`: `Waiting::wait()` waits without freezing a fiber's event loop. Inside a fiber run by a `Scheduler` registered with `Waiting::within()`, it suspends only that fiber.

### Changed

- `http-client`: `Client::concurrently()` registers its event loop with `Waiting`, so a library that waits through `Waiting::wait()` inside a batch holds back only its own request.

## [0.9.0] - 2026-12-17

### Added

- `http-client`: `Client` speaks HTTP/2. It offers it through ALPN on `https://` and falls back to HTTP/1.1. The `http2` option takes `Http2::Negotiate` (the default), `Http2::Off` or `Http2::PriorKnowledge` for HTTP/2 without TLS. Requests to one origin share connections as streams, and a request the server says it never processed is sent once more when its body can be read again.

### Changed

- `http-client`: `connectionsPerOrigin` counts HTTP/2 connections as well as HTTP/1.1 ones.
- `http-client`: a new TCP connection no longer holds up the other requests of a batch.
- `http-client`: a `Transfer-Encoding` other than `chunked` throws `RequestError` over HTTP/2, which has no transfer codings. Set `http2: Http2::Off` to send such a request over HTTP/1.1.

### Fixed

- `http-client`: `Client` sets `TCP_NODELAY`, so a small write that follows another no longer waits up to 40 ms on Linux.
- `http-client`: the timeout holds while a server sends a response body faster than `Client` reads it.

## [0.8.0] - 2026-12-17

### Added

- `http-client`: `Client::concurrently()` sends a batch of requests through any PSR-18 client and returns `Responses`, keyed and ordered like the input, with `throwIfAnyFailed()` and the new `BatchFailed`. Inside a batch, a retry wait holds back only its own request, and `CircuitBreakingClient` sends one trial request at a time.
- `http-client`: the `connectionsPerOrigin` option caps the open connections per origin.

### Changed

- `http-client`: `Client` keeps at most 6 connections per origin by default, instead of 8 idle ones.

## [0.7.0] - 2026-12-17

### Added

- `http-client`: `RetryingClient` retries network failures, 429 responses and gateway errors with full-jitter exponential backoff and `Retry-After`, and never repeats a request that may have reached the server unless it's safe to repeat. `CircuitBreakingClient` breaks the circuit per origin and throws `CircuitOpen`. `ObservedClient` dispatches PSR-14 events and logs to PSR-3 with credentials redacted. `Client::resilient()` stacks them. Each wraps any PSR-18 client and waits on a PSR-20 clock.
- `http-client`: the `maxBodySize` and `redirectPolicy` options, and `NetworkFailure` cases in `FakeClient` lists.

### Changed

- `http-client` requires `psr/clock`, `psr/event-dispatcher`, `psr/log` and `psr-components/clock`.

### Fixed

- `http-client`: a `RequestError` for a request target with a space or control character gives the byte offset instead of quoting the target, which could hold credentials.

## [0.6.0] - 2026-12-17

### Added

- `http-client`: first release. `Client` is a PSR-18 client that speaks HTTP/1.1 over native sockets and TLS, with connect and overall timeouts, redirects that never downgrade to `http` or carry credentials to another origin, gzip and deflate decoding, keep-alive, and a response parser with limits against hostile servers. `Testing\FakeClient` answers from URI patterns, simulates network failures, and asserts on sent requests.

## [0.5.0] - 2026-12-17

### Added

- `event-dispatcher`: first release. `EventDispatcher` dispatches to a `ListenerProvider`, which matches listeners by class, parent class or interface, orders them by priority, and registers closures by their parameter type and methods through `subscribe()` and the `Listener` attribute. `NullEventDispatcher` does nothing, and `Testing\FakeEventDispatcher` records events.

## [0.4.0] - 2026-12-17

### Added

- `log`: first release. `Logger` writes line or JSON records to a stream, escapes control characters in line output, and never fails on a write. `NullLogger` discards, and `Testing\FakeLogger` asserts on level, message template, or closure.

## [0.3.0] - 2026-12-17

### Added

- `http-factory`: first release. `HttpFactory` is one stateless class that implements all six PSR-17 factories over `http-message`. `createStreamFromFile()` validates the mode, refuses directories, and throws where `fopen()` would warn.

## [0.2.0] - 2026-12-17

### Added

- `http-message`: first release. `Request`, `Response`, `ServerRequest` and `Uri` are immutable, with `#[\NoDiscard]` on every `with` method, beside `Stream`, `UploadedFile` and `ServerRequest::fromGlobals()`, which ignores `X-Forwarded-*` headers. Headers are validated as RFC 9110 requires, and `Uri` parses with PHP 8.5's RFC 3986 parser.
- `composer bench` benchmarks `http-message` against nyholm/psr7 and guzzlehttp/psr7, and CI fails when it takes more than 1.10 times nyholm's time on any operation.

## [0.1.0] - 2026-12-17

### Added

- `clock`: first release. `SystemClock`, the `SleepingClock` interface, and `FakeClock`, with `advance()`, `set()` and assertions on recorded sleeps.

[Unreleased]: https://github.com/psr-components/psr-components/compare/0.11.0...main
[0.11.0]: https://github.com/psr-components/psr-components/compare/0.10.0...0.11.0
[0.10.0]: https://github.com/psr-components/psr-components/compare/0.9.0...0.10.0
[0.9.0]: https://github.com/psr-components/psr-components/compare/0.8.0...0.9.0
[0.8.0]: https://github.com/psr-components/psr-components/compare/0.7.0...0.8.0
[0.7.0]: https://github.com/psr-components/psr-components/compare/0.6.0...0.7.0
[0.6.0]: https://github.com/psr-components/psr-components/compare/0.5.0...0.6.0
[0.5.0]: https://github.com/psr-components/psr-components/compare/0.4.0...0.5.0
[0.4.0]: https://github.com/psr-components/psr-components/compare/0.3.0...0.4.0
[0.3.0]: https://github.com/psr-components/psr-components/compare/0.2.0...0.3.0
[0.2.0]: https://github.com/psr-components/psr-components/compare/0.1.0...0.2.0
[0.1.0]: https://github.com/psr-components/psr-components/tree/0.1.0
