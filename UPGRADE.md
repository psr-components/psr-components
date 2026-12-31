# Upgrading

This file lists every rename and signature change that needs a change in your code, release by release. [CHANGELOG.md](CHANGELOG.md) has the full history.

## 0.11 to 1.0

Every constructor in an `Exceptions` namespace is marked `@internal`, except `NetworkError`'s and `InvalidDuration`'s, which PSR-18 clients and clocks of your own throw: the packages throw their exceptions, and code that catches them reads their properties, which stay public API. An exception's explanation is `$reason`, the last argument before `$previous`, and messages escape control characters in what they quote.

Every class, interface, trait and enum in an `Internal` namespace is marked `@internal` as well. None of them was ever public API, and PHPStan and Psalm now report code outside psr-components that uses one.

### psr-components/cache

- `Testing\Saved` → `Testing\Cached`, with the same properties
- `FakeCache::saved()` → `FakeCache::cached()`
- A `FakeCache::assertCached()` match closure receives the `Cached` record, not the bare value: `fn (mixed $value) => $value === 'abc'` → `fn (Cached $cached) => $cached->value === 'abc'`
- `InvalidExpectation::$times` and `InvalidExpectation::$returned` → `InvalidExpectation::$expectation`, which names the argument (`times` or `match`); the constructor is `(string $expectation, string $message)`
- New: `FakeCache::assertNotCached()` takes the same optional match as `assertCached()`, and `FakeCache::invalidated()` returns the invalidated tags
- `CacheItem::$expiration` → `CacheItem::$expiresAt`
- `ValueComputed::$duration` → `ValueComputed::$seconds`
- `CacheWriteFailed::$operation` is the string-backed enum `Events\Operation` instead of a string: `$event->operation === 'invalidateTags'` → `$event->operation === Operation::InvalidateTags`; `$event->operation->value` is the old string, and `json_encode()` writes it
- `Cache::get(string $key, callable $compute)` → `Cache::get(string $key, Closure $compute)`: pass a closure or a first-class callable, `$cache->get('k', [$repository, 'load'])` → `$cache->get('k', $repository->load(...))`; a class implementing `Cache` declares `Closure $compute`
- `save()` and `saveDeferred()` return `false` for an item another PSR-6 pool created, whose expiry they can't read: `$pool->save($otherPool->getItem('k')->set($v))` → `$pool->save($pool->getItem('k')->set($v))`

### psr-components/clock

- `FakeClock::$sleeps` → `FakeClock::slept()`: `$clock->slept()` returns the same list of seconds
- `FakeClock::assertNeverSlept()` → `FakeClock::assertNothingSlept()`
- `InvalidExpectation::$times` → `InvalidExpectation::$expectation`, which names the argument (`times` or `match`); the constructor is `(string $expectation, string $message)`
- A match closure that returns something other than a bool throws `InvalidExpectation`; it used to count as no match, so `assertNotSlept(fn ($s) => 1)` passed
- New: `FakeClock::reset()` forgets the recorded sleeps and keeps the current time
- `new InvalidDuration($seconds, $action)` → `new InvalidDuration($seconds, $operation)`, where `$operation` is the new string-backed enum `Operation` instead of a string: `'advance'` → `Operation::Advance`, `'wait'` → `Operation::Wait`, `'expect a sleep'` → `Operation::Expect`, and `Operation::Sleep` is the default; `InvalidDuration::$operation` holds it
- New: `VirtualClock`, an interface that extends `SleepingClock` with `advance(float|int $by): void`, which moves time and records no sleep, and `record(float|int $seconds): void`, which records a sleep and moves no time; `FakeClock` implements it
- `Waiting::wait()` inside a scheduled fiber treats only a `VirtualClock` as virtual time. A `SleepingClock` of your own that wraps `SystemClock` used to block the whole batch and now hands the wait to the scheduler. A fake clock of your own that should move its time forward instead: `final class StepClock implements SleepingClock` → `final class StepClock implements VirtualClock`, with `advance()` and `record()`
- `Scheduler::sleep(float $seconds)` → `Scheduler::sleep(float|int $seconds)`: a scheduler of your own widens its parameter
- `new Waiting()` → call `Waiting::wait()` and `Waiting::within()` statically; the constructor is private

### psr-components/container

- `InvalidExpectation::$times` → `InvalidExpectation::$expectation` (`times`); the constructor is `(string $expectation, string $message)`
- `Exceptions\PlanFileUnreadable` → `Exceptions\PlanFileNotReadable`, with the same properties
- A plan file written by 0.11 throws `PlanFileNotReadable`; run `writePlans()` again when you deploy 1.0
- `InvalidDefinition` extends `InvalidArgumentException` instead of `LogicException`; it is still a `LogicException`, so `catch (LogicException)` still catches it
- `new NotFound($id, $reason, $advice)` → `new NotFound($id, $reason)`; `NotFound::$reason` now ends with what to do next, such as "is an interface. Add a definition for it, …"
- `new Autowire(Other::class, …)` → `Autowire::of(Other::class, …)`: `new Autowire(StripeGateway::class, apiKey: $key)` → `Autowire::of(StripeGateway::class, apiKey: $key)`. `new Autowire(…)` takes only named constructor arguments, so a class name passed first throws `InvalidDefinition`, and `class:` reaches the constructor: `new Autowire(class: User::class)`
- `Container::with()` and `Container::scope()` carry `#[\NoDiscard]`: a call that throws the new container away now warns
- `new Container(plans: ...)` throws `PlanFileNotReadable` for a plan file, or a directory holding it, that belongs to a user other than the one PHP runs as or root, or that its group or other users can write, for a path through a symbolic link that sits in such a directory, and for a path through any directory that belongs to another user, whatever its mode. A deploy that writes the plans as one user for PHP-FPM running as another writes them as the FPM user or as root instead, or `chown`s the file and its directory to the FPM user or root, and keeps them below directories that belong to root or the FPM user, such as `/var/lib/app`, rather than in a tree the deploy user owns

### psr-components/event-dispatcher

- A match closure that returns something other than a bool throws `InvalidExpectation` (`$expectation` is `match`) instead of failing with `AssertionFailed`
- `new InvalidListener($listener, problem: …)` → `new InvalidListener($listener, reason: …)`, and the explanation is readable as `InvalidListener::$reason`
- `ListenerProvider::listenTo(string $event, callable $listener)` → `ListenerProvider::listenTo(string $event, Closure $listener)`: `listenTo(OrderPlaced::class, [$mailer, 'send'])` → `listenTo(OrderPlaced::class, $mailer->send(...))`, and `'handle_order'` → `handle_order(...)`

### psr-components/http-client

- `events:` → `dispatcher:` in `RetryingClient`, `CircuitBreakingClient`, `ObservedClient` and `Client::resilient()`: `Client::resilient(dispatcher: $dispatcher)`
- `random:` → `randomizer:` in `RetryingClient` and `Client::resilient()`: `Client::resilient(randomizer: new Randomizer(new Mt19937(1)))`
- `clock: null` → leave `clock` out: `clock` is `ClockInterface $clock = new SystemClock()` in `RetryingClient`, `CircuitBreakingClient` and `Client::resilient()`, and no longer accepts null
- `random: null` → leave `randomizer` out: `randomizer` is `Randomizer $randomizer = new Randomizer()` and no longer accepts null
- `CircuitBreakingClient(failures:)` → `CircuitBreakingClient(threshold:)`: `new CircuitBreakingClient($client, threshold: 5)`; `InvalidOption::$option` for it is now `threshold`
- `RetryScheduled::$reason` → `RetryScheduled::$cause`
- `NetworkFailure::sent()` → `NetworkError::$sent`: the enum keeps only its cases; read whether a request may have reached the server from the exception
- A `FakeClient` match closure that returns something other than a bool throws `InvalidExpectation` (`$expectation` is `match`) instead of failing with `AssertionFailed`
- `new NetworkError(…, detail: …)` → `new NetworkError(…, reason: …)`: `new NetworkError($request, NetworkFailure::Timeout, sent: true, reason: 'upstream timed out')`; the explanation is readable as `NetworkError::$reason`
- `problem:` → `reason:` in `InvalidOption`, `RequestError` and `ResponseError`, readable as `InvalidOption::$reason`, `RequestError::$reason` and `ResponseError::$reason`
- New: `BatchFailed::$total`, the number of requests in the batch
- A request made from a Fiber of another scheduler, such as Revolt, AMPHP or your own, blocks that Fiber until it returns
- On PHP 8.5, a socket numbered 1,024 or higher fails at once with `NetworkError` instead of timing out
- Composer installs `psr-components/async` and `psr-components/dns` with the client
- A TLS 1.2 server that offers no ECDHE suite with AEAD fails the handshake with `NetworkFailure::Tls`: pass `new Tls(legacy: true)` to reach it
- A host whose last label is a number, such as `127.1` or `0x7f.1`, is refused with `NetworkFailure::Resolve`: write the address in full, as `127.0.0.1`
- A host in brackets that is not an IPv6 address, such as `[v1.internal.example]`, `[example.com]` or `[127.0.0.1]`, fails with `NetworkFailure::Resolve` before any lookup, where the name or address inside the brackets used to be looked up and connected to: write a name or an IPv4 address without brackets
- A host outside ASCII fails with `NetworkFailure::Resolve` before any lookup, where it used to be handed to the system's lookup: convert it with `idn_to_ascii()`
- An IPv6 host with a zone after `%25`, such as `[fe80::1%25en0]`, connects through that zone, where the zone used to be read as `25en0` and the connect failed; over https, an IPv6 host with a zone sends no server name and its certificate is checked against the address without the zone
- `connectTimeout` now includes the DNS lookup, so a slow lookup leaves less of it for the connect and the handshake
- A response whose connection is reset before it ends fails with `NetworkFailure::Closed`, a body delimited by the close of the connection included, where that body used to come back cut short as if it were whole
- New: `Client`'s `maxCompressionRatio`, after `maxBodySize`, 100 by default: a call that passes `redirectPolicy`, `connectionsPerOrigin` or `http2` by position passes them by name instead, and `maxCompressionRatio: null` restores unlimited decompression

### psr-components/http-factory

- New: `FileNotOpened::$reason`, the reason PHP gave

### psr-components/http-handlers

- A match closure that returns something other than a bool throws `InvalidExpectation` (`$expectation` is `match`) instead of failing with `AssertionFailed`
- `Pipeline::pipe()` carries `#[\NoDiscard]`: `$pipeline->pipe($auth);` never added the middleware and now warns; write `$pipeline = $pipeline->pipe($auth);`

### psr-components/http-message

- `new ServerRequest($method, $uri, $serverParams, $headers, $body, $protocolVersion)` → `new ServerRequest($method, $uri, $headers, $body, $protocolVersion, $serverParams)`, the order `Request` uses: `new ServerRequest('POST', '/users', ['Content-Type' => 'application/json'], $body, serverParams: $_SERVER)`. A call that passed server params third now passes them as headers; name the argument or move it last
- `InvalidReasonPhrase::$reason` → `InvalidReasonPhrase::$phrase`
- `new UploadedFileMoveFailed($reason, $target)` → `new UploadedFileMoveFailed($target, $reason)`; `$target` is `null` when the upload was never available
- `new InvalidUploadedFile($given, $message)` → `new InvalidUploadedFile($given, $reason)`, readable as `InvalidUploadedFile::$reason`
- New: `StreamFailed::$reason`, `UploadedFileMoveFailed::$reason`, `InvalidUri::$reason` and `InvalidHeader::$type`
- `ServerRequest::fromGlobals()` leaves out a header field it can't hold instead of throwing `InvalidHeader`; a `catch (InvalidHeader $e)` around it that answered 400 no longer runs, and the raw value is still in `getServerParams()`
- `new Uri('https:///v1')` and any other `http`, `https`, `ws` or `wss` URI with `//` but no host throws `InvalidUri` instead of dropping the empty authority
- `Stream::getSize()` returns `null` for a pipe, a socket or any stream other than a file, `php://temp`, `php://memory` or a userland stream wrapper's regular file, where it returned what `fstat()` reported
- A `Request`, `ServerRequest`, `Response` or `Uri` serialized by 0.11 no longer unserializes: `unserialize()` throws an `Error` that reports invalid serialization data. When you upgrade, clear every cache or store that holds serialized messages or URIs, such as an HTTP response cache, sessions, or queued jobs
- `serialize()` throws `Exception` for an `UploadedFile` that stands for a file on disk, such as every upload `ServerRequest::fromGlobals()` reads, and so for a `ServerRequest` that holds one, since PHP deletes the file when the request ends; an `UploadedFile` built from a stream still serializes. An `UploadedFile` serialized by 0.11 no longer unserializes. Move the file with `moveTo()` before storing the request, or store `withUploadedFiles([])` and the moved paths instead

### psr-components/link

- `Exceptions\UnserializableLink` → `Exceptions\LinkNotWritable`, with the same properties: `catch (UnserializableLink $e)` → `catch (LinkNotWritable $e)`
- `new InvalidLink($reason, $attribute)` → `new InvalidLink($attribute, $reason)`
- `Links::getIterator(): ArrayIterator` → `Links::getIterator(): Iterator`: code that calls `ArrayIterator` methods such as `offsetGet()` on it reads `Links::getLinks()` instead
- `Link::withHref()`, `withRel()`, `withoutRel()`, `withAttribute()`, `withoutAttribute()`, `Links::withLink()`, `withoutLink()` and `addTo()` carry `#[\NoDiscard]`: `$links->addTo($response);` never added the header and now warns; write `$response = $links->addTo($response);`

### psr-components/log

- `Testing\LogRecord` → `Testing\Logged`, with the same properties: `fn (LogRecord $record) => …` → `fn (Logged $record) => …`
- `FakeLogger::records()` → `FakeLogger::logged()`
- `InvalidExpectation::$times` → `InvalidExpectation::$expectation`, which names the argument (`times` or `match`); the constructor is `(string $expectation, string $message)`
- A match closure that returns something other than a bool throws `InvalidExpectation` instead of failing with `AssertionFailed`
- `new Logger($stream)` with something that is neither a path nor an open stream, such as a closed resource, throws `Exceptions\InvalidStream`, a `Psr\Log\InvalidArgumentException`, instead of `StreamNotOpened`: `catch (StreamNotOpened $e)` → `catch (InvalidStream $e)` around such a call. `StreamNotOpened` still reports a path that can't be opened and a read-only stream
- New: `StreamNotOpened::$reason`
- New: `Logger(level:)` accepts a PSR-3 string as well as a `LogLevel`: `new Logger(level: 'warning')` or `new Logger(level: Psr\Log\LogLevel::WARNING)`

### psr-components/simple-cache

- A `FakeSimpleCache::assertWritten()` match closure receives the `Written` record, not the bare value: `fn (array $forecast) => $forecast !== []` → `fn (Written $written) => $written->value !== []`
- `InvalidExpectation::$times` and `InvalidExpectation::$returned` → `InvalidExpectation::$expectation`, which names the argument (`times` or `match`); the constructor is `(string $expectation, string $message)`
- New: `FakeSimpleCache::assertNotWritten()` takes the same optional match as `assertWritten()`, `FakeSimpleCache::deleted()` returns the deleted keys and `FakeSimpleCache::cleared()` the number of clears
- `new InvalidKey($key, $reason, $previous, $advice)` → `new InvalidKey($key, $reason, $previous)`; the message picks its advice
- `SimpleCache::getMultiple()` and `FakeSimpleCache::getMultiple()` return `iterable` instead of `Generator`, as PSR-16 declares: code that calls `current()`, `send()` or `getReturn()` on the result reads it with `foreach` or `iterator_to_array()`
