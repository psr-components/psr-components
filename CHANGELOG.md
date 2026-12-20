# Changelog

All notable changes to psr-components are recorded here. Every package shares one version number. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and from 1.0.0 the suite follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html) as [VERSIONING.md](VERSIONING.md) describes.

## [Unreleased]

### Added

- `psr-components/http-client`: `Client` takes `credentialHeaders`, a list of header names, empty by default, that a redirect to another origin drops along with the headers the client already treats as credentials, so a custom credential such as `X-JFrog-Art-Api` doesn't reach the redirect's target. Over HTTP/2, those headers go out as never-indexed fields, as the built-in credential headers do, so no HPACK table keeps them. A name that isn't an HTTP token throws `InvalidOption`.
- `psr-components/http-client`: `Client` takes `maxCompressionRatio`, 100 by default: once more than 16 MiB of a response body has been decompressed, a body that has grown past that many times the bytes received throws `ResponseError`, as `maxBodySize` does, so a small compressed response can't fill memory or disk. Pass `null` for no limit.
- `psr-components/container`: `writePlans()` takes a class name as its third argument and writes the plans as that class, for Composer's autoloader and `opcache.preload`, and `new Container(plansClass: ...)` builds from it. A plans class skips the ownership and mode checks the plan file passes, so it is only as safe as the directory it's deployed to, like the rest of the app's code; the README explains when to use which. In the `php:8.5-cli` benchmark image, a plans class builds the 50-service graph in 13 μs, against 21 μs from a plan file behind a release link.

### Changed

- `psr-components/cache`: `FakeCache` speaks the suite's testing vocabulary: `Testing\Saved` is now `Testing\Cached` and `FakeCache::saved()` is now `FakeCache::cached()`, match closures receive the `Cached` record instead of the bare value, so they can check tags and expiry, `assertNotCached()` takes the same match as `assertCached()`, and the new `FakeCache::invalidated()` returns the invalidated tags. `Testing\InvalidExpectation` takes `(string $expectation, string $message)` and names the argument at fault in `$expectation`, as in every package. `CacheItem::$expiration` is now `CacheItem::$expiresAt` and `ValueComputed::$duration` is now `ValueComputed::$seconds`, and `CacheWriteFailed::$operation` is the new string-backed enum `Events\Operation` instead of a string, with the old strings as its values. Exception constructors are marked `@internal`, and messages escape control characters in the reasons they quote. `Cache::get()` takes its compute callback as a `Closure` instead of a `callable`. [UPGRADE.md](UPGRADE.md) lists each change.
- `psr-components/cache`: reads and writes are faster. In the `php:8.5-cli` benchmark image, a `getItem()` hit in `MemoryPool` takes 0.19 μs instead of 0.64 μs, a miss and `save()` 0.79 μs instead of 1.59 μs, a `Cache::get()` hit 0.22 μs instead of 0.47 μs, a hit on a tagged item 0.43 μs instead of 1.12 μs, and a hit in `ApcuPool` 0.44 μs instead of 1.07 μs. `ApcuPool` writes shorter records: a value that needs no serializing and has no expiry, tags or recompute time is stored alone, and one without tags leaves them out. It still reads the records earlier versions wrote, so a shared APCu cache needs no clearing on upgrade, but earlier versions can't read the new records: rolling back to 0.11 while APCu memory survives, as it does across deploys in a PHP-FPM pool that isn't restarted, makes the records the new version wrote read as misses, without errors, until they're written again. `Cache::get()` draws a random number for early recomputation only when one could trigger it, so with a seeded `Randomizer` the sequence it advances through, and with it which call recomputes early, can differ from earlier versions; the chance of an early recomputation is unchanged.
- `psr-components/clock`: `FakeClock::$sleeps` is now the method `FakeClock::slept()`, `assertNeverSlept()` is now `assertNothingSlept()`, and the new `FakeClock::reset()` forgets the recorded sleeps. A match closure that returns something other than a bool throws `Testing\InvalidExpectation` instead of counting as no match, which let `assertNotSlept()` pass by accident. `InvalidExpectation` takes `(string $expectation, string $message)` and names the argument at fault in `$expectation`. `InvalidDuration` takes the call it rejects as the new enum `Operation` instead of a string and exposes it as `InvalidDuration::$operation`, and `InvalidTime` and `InvalidTimezone` escape control characters in the text they quote. Exception constructors are marked `@internal`, except `InvalidDuration`'s, which clocks of your own throw. The new `VirtualClock` interface marks a clock whose time is virtual, and `FakeClock` implements it. `Waiting::wait()` inside a scheduled fiber treats only a `VirtualClock` as virtual time, so a `SleepingClock` that wraps `SystemClock` hands its wait to the scheduler instead of blocking every fiber in the batch. `Scheduler::sleep()` takes `float|int`, like `SleepingClock::sleep()`, and `Waiting` can't be instantiated. [UPGRADE.md](UPGRADE.md) lists each change.
- `psr-components/container`: `Testing\InvalidExpectation` takes `(string $expectation, string $message)` and names the argument at fault in `$expectation`, as in every package. `PlanFileUnreadable` is now `PlanFileNotReadable`, beside `PlanFileNotWritable`, `InvalidDefinition` extends `InvalidArgumentException`, and `NotFound` no longer takes an advice argument: `NotFound::$reason` ends with what to do next. Exception constructors are marked `@internal`. `Autowire` takes only constructor arguments, so a parameter named `$class` can be passed, and the new `Autowire::of()` builds a class other than the key's. `Container::with()` and `Container::scope()` carry `#[\NoDiscard]`. Classes in `Internal` namespaces are marked `@internal`. [UPGRADE.md](UPGRADE.md) lists each change.
- `psr-components/container`: the plan file is generated PHP code. `writePlans()` writes a class with a method for each planned service that builds it as `Container` does, with the same scopes, cycle checks, errors and events, and `new Container(plans: ...)` runs that code after the same checks on the file. `get()` of a built service skips a lookup, `scope()` copies less, and a container no longer forms a reference cycle with its internals, so dropping one frees its services without waiting for PHP's cycle collector. In the `php:8.5-cli` benchmark image, building a 50-service graph from a plan file behind a release link takes 21 μs instead of 32 μs, opening a scope and building a scoped service in it 0.54 μs instead of 0.60 μs, and `get()` of a built service 0.03 μs instead of 0.05 μs. Plan files written by 0.11 still work, without generated code, until `writePlans()` replaces them; 0.11 can't read the new files, so a rollback needs its own `writePlans()`. `Container` is no longer a `readonly` class; it stays `final`.
- `psr-components/event-dispatcher`: a `FakeEventDispatcher` match closure that returns something other than a bool throws `Testing\InvalidExpectation` instead of failing the assertion, as in every fake. `InvalidListener` takes and exposes its explanation as `InvalidListener::$reason`, and escapes control characters in it. Its constructor is marked `@internal`. `ListenerProvider::listenTo()` takes a `Closure` instead of a `callable`, like `listen()`. [UPGRADE.md](UPGRADE.md) lists each change.
- `psr-components/event-dispatcher`: dispatching over a `ListenerProvider` is faster: `EventDispatcher` reads the listeners the provider has cached for an event class without calling it, and returns the event at once when no listener matches. In the `php:8.5-cli` benchmark image, a dispatch with no listeners takes 0.07 μs instead of 0.09 μs, also when the provider has listeners for other events, a dispatch to one listener 0.11 μs instead of 0.12 μs, and to ten listeners 0.32 μs instead of 0.34 μs. Any other PSR-14 provider is asked on every dispatch, as before. A `ListenerProvider` made without its constructor, such as by `ReflectionClass::newInstanceWithoutConstructor()` or by unserializing an empty provider that 0.11 serialized, throws an `Error` when used instead of acting as an empty provider. The event-dispatcher benchmarks gain a dispatch of an event nobody listens to through a provider with listeners for other events.
- `psr-components/http-client`: collaborators take the names the rest of the suite uses: `events` is now `dispatcher` and `random` is now `randomizer` in `RetryingClient`, `CircuitBreakingClient`, `ObservedClient` and `Client::resilient()`, and `clock` and `randomizer` default to `new SystemClock()` and `new Randomizer()` instead of accepting null. `CircuitBreakingClient`'s `failures` option is now `threshold`, `RetryScheduled::$reason` is now `RetryScheduled::$cause`, and `NetworkFailure::sent()` is gone; read `NetworkError::$sent` instead. A `FakeClient` match closure that returns something other than a bool throws `InvalidExpectation` instead of failing the assertion. `NetworkError`, `RequestError`, `ResponseError` and `InvalidOption` take and expose their explanation as `$reason`, `BatchFailed::$total` holds the size of the batch, and `BatchFailed` escapes control characters in request keys. Exception constructors are marked `@internal`, except `NetworkError`'s, which other PSR-18 clients can throw. Classes in `Internal` namespaces are marked `@internal`. [UPGRADE.md](UPGRADE.md) lists each change.
- `psr-components/http-client`: sending is faster. The event loop reuses up to 32 idle Fibers per process instead of creating one per request, a batch of HTTP/2 requests writes the HEADERS of the requests it starts together in one write, sockets are read up to 64 KiB at a time instead of through PHP's 8 KiB stream buffer, and each request does less bookkeeping. In the `php:8.5-cli` benchmark image, 20 GETs at once take 507 μs instead of 650 μs over HTTP/1.1 and 552 μs instead of 988 μs over HTTP/2, a GET with a 1 MiB response 193 μs instead of 347 μs, a GET with a 1 KiB response 22 μs instead of 29 μs, and a POST of 64 KiB 45 μs instead of 53 μs. Because the Fibers are reused, `Fiber::getCurrent()` inside a request, such as in a stream factory, a redirect policy or a listener, can return the same Fiber object for consecutive requests, so state keyed on a Fiber must not outlive the request that set it.
- `psr-components/http-factory`: `FileNotOpened` exposes the reason PHP gave as `FileNotOpened::$reason` and escapes control characters in the mode and the reason, and `InvalidUriType` says what to pass instead. Exception constructors are marked `@internal`. `HttpFactory` is a readonly class. [UPGRADE.md](UPGRADE.md) lists each change.
- `psr-components/http-handlers`: a `FakeHandler` match closure that returns something other than a bool throws `Testing\InvalidExpectation` instead of failing the assertion, as in every fake. Exception messages escape control characters in their reasons, and exception constructors are marked `@internal`. `Pipeline::pipe()` carries `#[\NoDiscard]`, so PHP warns when its new pipeline is thrown away. [UPGRADE.md](UPGRADE.md) lists each change.
- `psr-components/http-message`: `ServerRequest`'s constructor takes `Request`'s arguments in `Request`'s order, then the server params: `($method, $uri, $headers, $body, $protocolVersion, $serverParams)`, as in nyholm/psr7 and guzzlehttp/psr7. It took the server params third, so `new ServerRequest('GET', $uri, ['Accept' => 'text/html'])` stored the headers as server params. `InvalidReasonPhrase::$reason` is now `InvalidReasonPhrase::$phrase`; `StreamFailed`, `UploadedFileMoveFailed`, `InvalidUploadedFile` and `InvalidUri` expose their explanation as `$reason`, last among their arguments, and `InvalidHeader::$type` is readable. `StreamFailed`, `UploadedFileMoveFailed`, `InvalidStream` and `InvalidParsedBody` messages say what to do next, and `UploadedFileMoveFailed` escapes control characters in the target path. Exception constructors are marked `@internal`. Classes in `Internal` namespaces are marked `@internal`. [UPGRADE.md](UPGRADE.md) lists each change.
- `psr-components/link`: `UnserializableLink` is now `LinkNotWritable`, and `InvalidLink` takes the attribute at fault before the reason, like every other exception. Exception constructors are marked `@internal`. `Links::getIterator()` declares `Iterator` instead of `ArrayIterator`, and `Link` and `Links` withers and `Links::addTo()` carry `#[\NoDiscard]`. [UPGRADE.md](UPGRADE.md) lists each change.
- `psr-components/link`: building and writing links are faster. A new `Link` checks its href and string attribute values for line breaks, NUL bytes and non-ASCII bytes with one regular expression instead of one per value, and writing checks a link's attribute values for characters that need encoding in one pass instead of one per value. In the `php:8.5-cli` benchmark image, writing five links takes 0.90 times symfony/web-link's time instead of 0.96, five links with three attributes each take 13% less time than before, and building five links takes 1.22 times symfony/web-link's time instead of 1.25. What a link accepts and rejects, and what it writes, is unchanged.
- `psr-components/log`: `Testing\LogRecord` is now `Testing\Logged` and `FakeLogger::records()` is now `FakeLogger::logged()`, matching the assertion they serve. A match closure that returns something other than a bool throws `Testing\InvalidExpectation` instead of failing the assertion, and `InvalidExpectation` takes `(string $expectation, string $message)` and names the argument at fault in `$expectation`. `Logger` throws the new `Exceptions\InvalidStream`, a `Psr\Log\InvalidArgumentException`, for something that is neither a path nor an open stream, instead of `StreamNotOpened`, which keeps reporting paths it can't open and read-only streams and now exposes `StreamNotOpened::$reason`. Exception constructors are marked `@internal`. `Logger` takes its minimum level as a `LogLevel` or a PSR-3 string, and `NullLogger` is a readonly class. [UPGRADE.md](UPGRADE.md) lists each change.
- `psr-components/simple-cache`: `FakeSimpleCache` match closures receive the `Written` record instead of the bare value, `assertNotWritten()` takes the same match as `assertWritten()`, and the new `FakeSimpleCache::deleted()` and `FakeSimpleCache::cleared()` return the deleted keys and the number of clears. `Testing\InvalidExpectation` takes `(string $expectation, string $message)` and names the argument at fault in `$expectation`. `InvalidKey` no longer takes an advice argument; its message picks the advice. Exception constructors are marked `@internal`. `SimpleCache::getMultiple()` and `FakeSimpleCache::getMultiple()` declare PSR-16's `iterable` instead of `Generator`. [UPGRADE.md](UPGRADE.md) lists each change.
- `psr-components/simple-cache`: reads and writes are faster, with each key list checked in one pass and, over a `Cache` pool, `set()` and `getMultiple()` handed straight to it. In the `php:8.5-cli` benchmark image, a `get()` hit takes 0.19 μs instead of 0.43 μs, `set()` 0.48 μs instead of 1.44 μs, `getMultiple()` of ten keys 2.47 μs instead of 5.31 μs, and a `get()` hit in APCu 0.42 μs instead of 0.88 μs.
- The cache and simple-cache benchmarks gain items that expire, and CI fails a change that makes either package take more than 1.10 times symfony/cache's time on any of them, except an `ApcuPool` hit on an item with an expiry, which it reports without gating, as [CONTRIBUTING.md](CONTRIBUTING.md) explains.

### Fixed

- `psr-components/cache`: `getItems()`, `deleteItems()` and `fetchMany()` throw `InvalidKey`, a PSR-6 `InvalidArgumentException`, for a key that isn't a string, such as the int PHP makes of `'123'` in `array_keys()`, instead of a `TypeError`. `save()` and `saveDeferred()` return `false` and dispatch `CacheWriteFailed` with `Operation::Save` for an item from another PSR-6 pool, whose expiry PSR-6 gives no way to read, instead of storing it with the pool's default lifetime, which kept it forever without one. `FakeCache` does the same.
- `psr-components/container`: `new Container(plans: ...)` checks the plan file before it runs it: the file and its directory must belong to the user PHP runs as or to root, and neither may be writable by its group or other users, nor may any directory holding a symbolic link on the way to the file, every other directory on the path must belong to that user or root too, whatever its mode, and none may be writable by its group or other users unless it is a sticky directory, such as `/tmp`, whose entry on the path belongs to that user or root, or it throws `PlanFileNotReadable` saying what to fix, so another local user can't plant code, or a link to other code, in a shared directory such as `/tmp`, nor rename a directory they own on the path between the check and the include. A plan path that holds a NUL byte throws `PlanFileNotReadable` instead of a `ValueError`. `writePlans()` creates the file with mode `0644` narrowed by the umask instead of always `0644`, and a relative path is read from the current directory, where `writePlans()` writes it, instead of through `include_path`. When PHP can't tell the current directory, both refuse a relative path, with `PlanFileNotWritable` or `PlanFileNotReadable`, instead of resolving it in different places.
- `psr-components/http-client`: a redirect to another origin drops every header whose name contains `key`, `token`, `secret`, `auth`, `session`, `pass`, `pwd`, `signature`, `credential`, `jwt`, `bearer` or `csrf`, the names logs redact by default, and `Cookie2`, instead of only `Authorization`, `Cookie` and `Proxy-Authorization`, so a header such as `X-Api-Key` no longer reaches the redirect's target. Decoding a chunked response takes time linear in its size, where a feed of tiny chunks took quadratic time, and follows RFC 9112: whitespace before a chunk size, a chunk extension that isn't a token or quoted string, such as one holding a bare CR or NUL, and a trailer line that isn't a valid header field throw `ResponseError`, where the decoder accepted them, and a header value with a long run of spaces or tabs is read instead of being reported as an invalid field. A request body of unknown size, such as a pipe, goes out chunked: a stream that isn't seekable and reports a size of 0 counts as unknown, where the client sent `Content-Length: 0` and then refused the body, and retries and redirects no longer resend such a body. On a GET, HEAD, OPTIONS or TRACE that sets neither `Content-Length` nor `Transfer-Encoding`, such a stream counts as empty, so the request still goes out without a body and can be retried and redirected. A stream that reports a negative size counts as unknown too, where it went out as `Content-Length: -1`. A gzip response made of several members decodes in full, where the client kept only the first member or failed, depending on where a read ended, and bytes after the end of the compressed stream throw `ResponseError` instead of being dropped, while `maxCompressionRatio` still counts every member. A body longer than its `Content-Length` or than the size its stream reported throws `RequestError` before the request is complete: the client holds back the last bytes until a read confirms the body has ended and otherwise closes the connection, or resets the stream over HTTP/2, so the server never receives a complete request with a truncated body, where it received the declared bytes as a whole request. A body that doesn't match the size its stream reported no longer says to remove a `Content-Length` the caller never set, and a path that starts with `//` is sent as written instead of with one slash. The README says that `redirects: 0` returns every 3xx as a response, as HTTPlug clients do and php-http/client-integration-tests expects, and that a request's protocol version doesn't pick the protocol.
- `psr-components/http-handlers`: `Emitter::emit()` throws `InvalidResponse` before sending anything for a header name that isn't an HTTP token, such as `Set-Cookie: a=b; X`, which went out as a different header, and for a reason phrase with a control character, which made PHP drop the status line and send 200, and for a header named `Status`, which PHP-FPM and other CGI servers read as the status, so a 200 response could go out as a 302. Responses from other PSR-7 libraries that don't validate these reached the client.
- `psr-components/http-message`: `Stream::getSize()` returns `null` for a pipe, a socket and any other stream whose length isn't known, instead of the 0 or the buffered byte count `fstat()` reports, and keeps the size of a regular file opened through a userland stream wrapper such as vfsStream, and a stream whose resource other code closed reports itself as neither readable, writable nor seekable. An `http`, `https`, `ws` or `wss` URI with `//` but no host, such as `https:///v1`, throws `InvalidUri` instead of losing its authority. `ServerRequest::fromGlobals()` leaves out a header field it can't hold instead of throwing `InvalidHeader` before any error handling runs. `Request`, `ServerRequest`, `Response`, `Uri` and `UploadedFile` check what they unserialize as their constructors do, so a tampered payload throws instead of producing, for example, a header with a line break. An `UploadedFile` that stands for a file on disk refuses to be serialized, and a payload that names a path throws, so a crafted payload can't point an upload at a file such as `/etc/passwd`. A payload serialized by 0.11 throws too, so clear caches that hold serialized messages when upgrading, as [UPGRADE.md](UPGRADE.md) says.

## [0.11.0] - 2026-12-19

### Added

- `psr-components/container`: the first release. `Container` implements PSR-11 and autowires concrete classes from their constructors, with aliases, factories, instances, and `Autowire` arguments as definitions. Services are shared by default; `#[Scoped]` services live for one `scope()` and the root refuses them, and `#[Lazy]` services are native lazy objects. `writePlans()` writes a plan file at deploy time that replaces reflection in production, and `verify()` checks the whole graph in a test. `Testing\FakeContainer` records lookups for assertions.
- `psr-components/http-handlers`: the first release. `Pipeline` implements PSR-15's request handler and middleware interfaces and runs middleware objects, closures, and container IDs resolved only when a request reaches them, then a fallback. `pipe()` appends, and a pipeline nests inside another as middleware. `Emitter` sends a response through the SAPI: the response's headers replace earlier ones, other headers and cookies stay, and the body streams in chunks. `Testing\FakeHandler` records requests for assertions.
- `psr-components/link`: the first release. `Link` and `Links` implement PSR-13's evolvable interfaces and refuse, when a link is built, any value a `Link` header can't carry. `Links::from()` reads the `Link` header of a PSR-7 message or a string following RFC 8288, decoding `title*` and resolving relative links against a base, and skips what it can't read instead of throwing. `Links::addTo()` and `(string) $links` write the header back; what the parser returns always writes and parses back to the same links. Relation lookups ignore case for registered relations.
- `psr-components/all`: the first release. A metapackage that requires every published package in the suite at the same minor version, for applications that want them all in one `composer require`.

### Changed

- `psr-components/cache`, `psr-components/clock`, `psr-components/event-dispatcher`, `psr-components/http-client`, `psr-components/http-factory`, `psr-components/http-message`, `psr-components/log` and `psr-components/simple-cache` have no changes; they move to 0.11.0 because every package shares one version.

## [0.10.0] - 2026-12-18

### Added

- `psr-components/cache`: the first release. PSR-6 pools `MemoryPool`, `FilesystemPool` and `ApcuPool` implement `Cache`, which adds `get()`, computing a missing value once per key across processes and recomputing early before expiry, `invalidateTags()` for tags, `fetch()` and `fetchMany()`, which read values without building items, and `put()`, which writes a value without reading the key first. `MemoryPool` holds 1000 items by default, evicting the least recently used. `FilesystemPool` refuses a directory another local user could write. `Testing\FakeCache` records saves and invalidations for assertions.
- `psr-components/simple-cache`: the first release. `SimpleCache` implements PSR-16 over any PSR-6 pool, a 1000-entry `MemoryPool` by default, and reads the psr-components/cache pools without building items. `getMultiple()` returns a generator that keeps numeric keys as strings, and `setMultiple()` writes nothing when any value can't be serialized. `Testing\FakeSimpleCache` records writes, deletes, and clears for assertions.
- `psr-components/clock`: `Waiting::wait()` waits without freezing a fiber's event loop. Outside fibers it blocks through the clock; inside a fiber run by a `Scheduler` registered with `Waiting::within()`, it suspends only that fiber; inside any other fiber it returns `false` without waiting.

### Changed

- `psr-components/http-client`: `Client::concurrently()` registers its event loop with the clock's `Waiting`, so any library that waits through `Waiting::wait()` inside a batch holds back only its own request. Retry waits use the same mechanism.
- `psr-components/http-message`, `psr-components/http-factory`, `psr-components/log` and `psr-components/event-dispatcher` have no changes; they move to 0.10.0 because every package shares one version.

## [0.9.0] - 2026-12-17

### Added

- `psr-components/http-client`: `Client` speaks HTTP/2. It offers HTTP/2 through ALPN on `https://` and falls back to HTTP/1.1 when the server doesn't choose it; the new `http2` option takes the new `Http2` enum: `Http2::Negotiate` (the default), `Http2::Off`, or `Http2::PriorKnowledge` for HTTP/2 without TLS (h2c). Requests to one origin share HTTP/2 connections as streams, up to the stream limit the server announces. A request the server says it never processed, through `REFUSED_STREAM` or a GOAWAY, is sent once more on another connection whatever its method, when its body can be read again; otherwise it throws `NetworkError` with `$sent` false.

### Changed

- `psr-components/http-client`: `connectionsPerOrigin` counts HTTP/2 connections as well as HTTP/1.1 ones.
- `psr-components/http-client`: `Client` opens TCP connections without blocking, so a new connection no longer holds up the other requests in a `Client::concurrently()` batch. When the first address of a host fails, it tries the others with a blocking connect, as before.
- `psr-components/http-client`: a request with a `Transfer-Encoding` other than `chunked` throws `RequestError` when it would go over HTTP/2, which has no transfer codings. Under the default `Http2::Negotiate` that is any `https://` server that chooses HTTP/2; set `http2: Http2::Off` to keep sending such requests over HTTP/1.1.
- `psr-components/http-client`: `ResponseError` messages end with "Check that the server speaks HTTP correctly" instead of naming HTTP/1.1.
- `psr-components/clock`, `psr-components/http-message`, `psr-components/http-factory`, `psr-components/log` and `psr-components/event-dispatcher` have no changes; they move to 0.9.0 because every package shares one version.

### Fixed

- `psr-components/http-client`: `Client` turns off Nagle's algorithm (`TCP_NODELAY`), so a small write that follows another, such as a short request body after its headers, no longer waits up to 40 ms for the server's delayed acknowledgement on Linux.
- `psr-components/http-client`: the timeout holds while a server keeps sending a response body faster than `Client` reads it; before, a steady stream of bytes could keep a request running past its timeout.

## [0.8.0] - 2026-12-17

### Added

- `psr-components/http-client`: `Client::concurrently()` sends a batch of requests through any PSR-18 client and returns `Responses`, keyed and ordered like the input, with `Responses::throwIfAnyFailed()` and the new `BatchFailed`. With `Client` at the bottom of the stack, the whole batch runs on one event loop. Inside a batch, retry waits hold back only their own request, `CircuitBreakingClient` sends one trial request at a time and refuses the others with `CircuitOpen::$trial`, and outcomes of requests that started before a circuit opened or closed no longer change it. The new `Client` option `connectionsPerOrigin` caps open connections per origin.

### Changed

- `psr-components/http-client`: `Client` keeps at most `connectionsPerOrigin` connections per origin, 6 by default, instead of 8 idle ones.
- `psr-components/clock`, `psr-components/http-message`, `psr-components/http-factory`, `psr-components/log` and `psr-components/event-dispatcher` have no changes; they move to 0.8.0 because every package shares one version.

## [0.7.0] - 2026-12-17

### Added

- `psr-components/http-client`: `RetryingClient`, which retries network failures, 429 responses and gateway errors with full-jitter exponential backoff, honours `Retry-After`, caps the whole call with `maxElapsed`, and never repeats a request that may have reached the server unless it's safe to repeat; `CircuitBreakingClient`, a per-origin circuit breaker that throws the new `CircuitOpen` and reports through `openUntil()` until when an origin is refused; `ObservedClient`, which dispatches the PSR-14 events `RequestSending`, `ResponseReceived`, `RequestFailed`, `RetryScheduled`, `CircuitOpened` and `CircuitClosed` and logs to PSR-3 with credentials redacted from URIs and headers and the messages of other clients' exceptions withheld; and `Client::resilient()`, which stacks them. All of them wrap any PSR-18 client and wait on a PSR-20 clock, so `FakeClock` makes them instant in tests. `Client` gains the `maxBodySize` and `redirectPolicy` options, and `FakeClient` lists can hold `NetworkFailure` cases.

### Changed

- `psr-components/http-client` now requires `psr/clock`, `psr/event-dispatcher`, `psr/log` and `psr-components/clock`.
- `psr-components/clock`, `psr-components/http-message`, `psr-components/http-factory`, `psr-components/log` and `psr-components/event-dispatcher` have no changes; they move to 0.7.0 because every package shares one version.

### Fixed

- `psr-components/http-client`: a `RequestError` for a request target with a space or control character gives the byte offset instead of quoting the target, which could hold credentials or a query string.

## [0.6.0] - 2026-12-17

### Added

- `psr-components/http-client`: `Client`, a PSR-18 client speaking HTTP/1.1 over native sockets and TLS, with connect and overall timeouts on the monotonic clock, redirects that never downgrade to http or carry credentials to another origin, gzip and deflate decoding, keep-alive connection reuse, and a response parser with limits against hostile servers; `Tls`; the `NetworkFailure` enum; and `Testing\FakeClient`, which answers from URI patterns, simulates network failures, and asserts on sent requests. Exceptions: `RequestError`, `NetworkError`, `ResponseError`, `InvalidOption`, `Testing\InvalidExpectation` and `Testing\AssertionFailed`.
- The benchmarks compare `Client` with Guzzle and Symfony HttpClient; CI reports those results without gating on them.

### Changed

- `psr-components/clock`, `psr-components/http-message`, `psr-components/http-factory`, `psr-components/log` and `psr-components/event-dispatcher` have no changes; they move to 0.6.0 because every package shares one version.

## [0.5.0] - 2026-12-17

### Added

- `psr-components/event-dispatcher`: `EventDispatcher` and `ListenerProvider`, which matches listeners by class, parent class, or interface, orders them by priority, then registration, and registers closures by their parameter type, any callable for a named class, and attributed methods through `subscribe()` and the `Listener` attribute; `NullEventDispatcher`; and `Testing\FakeEventDispatcher`, which records events, optionally runs a provider's listeners, and asserts by class, closure, and count. Exceptions: `InvalidListener`, `Testing\InvalidExpectation` and `Testing\AssertionFailed`.
- The benchmarks compare `EventDispatcher` with symfony/event-dispatcher; CI reports those results without gating on them.

### Changed

- `psr-components/clock`, `psr-components/http-message`, `psr-components/http-factory` and `psr-components/log` have no changes; they move to 0.5.0 because every package shares one version.

## [0.4.0] - 2026-12-17

### Added

- `psr-components/log`: `Logger`, which writes line or JSON records to a stream with clock-driven timestamps, escapes control characters in line output and never fails on a write or on context JSON can't hold; `NullLogger`; the `LogLevel` and `Format` enums; and `Testing\FakeLogger`, whose assertions match on level, message template or closure, with an optional count. Exceptions: `InvalidLogLevel`, `StreamNotOpened`, `Testing\InvalidExpectation` and `Testing\AssertionFailed`.
- The benchmarks compare `Logger` with monolog; CI reports those results without gating on them.

### Changed

- `psr-components/clock`, `psr-components/http-message` and `psr-components/http-factory` have no changes; they move to 0.4.0 because every package shares one version.

## [0.3.0] - 2026-12-17

### Added

- `psr-components/http-factory`: `HttpFactory`, one stateless class implementing all six PSR-17 factory interfaces over http-message. `createStreamFromFile()` validates the mode, refuses directories and reports a failed `fopen()` as an exception instead of a warning. Exceptions: `InvalidUriType`, `InvalidResource`, `InvalidFileMode` and `FileNotOpened`.

### Changed

- `psr-components/clock` and `psr-components/http-message` have no changes; they move to 0.3.0 because every package shares one version.

## [0.2.0] - 2026-12-17

### Added

- `psr-components/http-message`: immutable `Request`, `Response`, `ServerRequest` and `Uri`, with `#[\NoDiscard]` on every `with` method; `Stream`, which keeps string bodies as strings until written; `UploadedFile`; and `ServerRequest::fromGlobals()`, which ignores `X-Forwarded-*` headers. Header names and values are validated per RFC 9110, rejecting line breaks and NUL bytes, and `Uri` parses with PHP 8.5's native RFC 3986 parser. Exceptions: `InvalidHeader`, `InvalidUri`, `InvalidMethod`, `InvalidRequestTarget`, `InvalidProtocolVersion`, `InvalidStatusCode`, `InvalidReasonPhrase`, `InvalidStream`, `StreamFailed`, `InvalidParsedBody`, `InvalidUploadedFile` and `UploadedFileMoveFailed`.
- `composer bench`, `composer bench:linux` and `composer bench:linux:jit`, which benchmark http-message against nyholm/psr7 and guzzlehttp/psr7. CI gates on `bench:linux`, in a pinned `php:8.5-cli` image with the JIT off, and fails when psr-components takes more than 1.10 times nyholm's time on any operation.

### Changed

- `psr-components/clock` has no changes; it moves to 0.2.0 because every package shares one version.

## [0.1.0] - 2026-12-17

### Added

- `psr-components/clock`: `SystemClock`, the `SleepingClock` interface, and `FakeClock` with `advance()`, `set()`, recorded sleeps and the `assertSlept()`, `assertNotSlept()` and `assertNeverSlept()` assertions. Exceptions: `InvalidDuration`, `InvalidTime`, `InvalidTimezone` and `InvalidExpectation`.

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
