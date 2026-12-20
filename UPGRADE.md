# Upgrading

This file lists every rename and signature change that needs a change in your code, release by release. [CHANGELOG.md](CHANGELOG.md) has the full history.

## 0.11 to 1.0

Every exception constructor is marked `@internal`, except `NetworkError`'s: the packages throw their exceptions, and code that catches them reads their properties, which stay public API. An exception's explanation is `$reason`, the last argument before `$previous`, and messages escape control characters in what they quote.

### psr-components/cache

- `Testing\Saved` → `Testing\Cached`, with the same properties
- `FakeCache::saved()` → `FakeCache::cached()`
- A `FakeCache::assertCached()` match closure receives the `Cached` record, not the bare value: `fn (mixed $value) => $value === 'abc'` → `fn (Cached $cached) => $cached->value === 'abc'`
- `InvalidExpectation::$times` and `InvalidExpectation::$returned` → `InvalidExpectation::$expectation`, which names the argument (`times` or `match`); the constructor is `(string $expectation, string $message)`
- New: `FakeCache::assertNotCached()` takes the same optional match as `assertCached()`, and `FakeCache::invalidated()` returns the invalidated tags
- `CacheItem::$expiration` → `CacheItem::$expiresAt`
- `ValueComputed::$duration` → `ValueComputed::$seconds`
- `CacheWriteFailed::$operation` is the enum `Events\Operation` instead of a string: `$event->operation === 'invalidateTags'` → `$event->operation === Operation::InvalidateTags`

### psr-components/clock

- `FakeClock::$sleeps` → `FakeClock::slept()`: `$clock->slept()` returns the same list of seconds
- `FakeClock::assertNeverSlept()` → `FakeClock::assertNothingSlept()`
- `InvalidExpectation::$times` → `InvalidExpectation::$expectation`, which names the argument (`times` or `match`); the constructor is `(string $expectation, string $message)`
- A match closure that returns something other than a bool throws `InvalidExpectation`; it used to count as no match, so `assertNotSlept(fn ($s) => 1)` passed
- New: `FakeClock::reset()` forgets the recorded sleeps and keeps the current time
- `new InvalidDuration($seconds, $action)` → `new InvalidDuration($seconds)`; the message no longer names the method that was called

### psr-components/container

- `InvalidExpectation::$times` → `InvalidExpectation::$expectation` (`times`); the constructor is `(string $expectation, string $message)`
- `Exceptions\PlanFileUnreadable` → `Exceptions\PlanFileNotReadable`, with the same properties
- `InvalidDefinition` extends `InvalidArgumentException` instead of `LogicException`; it is still a `LogicException`, so `catch (LogicException)` still catches it
- `new NotFound($id, $reason, $advice)` → `new NotFound($id, $reason)`; `NotFound::$reason` now ends with what to do next, such as "is an interface. Add a definition for it, …"

### psr-components/event-dispatcher

- A match closure that returns something other than a bool throws `InvalidExpectation` (`$expectation` is `match`) instead of failing with `AssertionFailed`
- `new InvalidListener($listener, problem: …)` → `new InvalidListener($listener, reason: …)`, and the explanation is readable as `InvalidListener::$reason`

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

### psr-components/http-factory

- New: `FileNotOpened::$reason`, the reason PHP gave

### psr-components/http-handlers

- A match closure that returns something other than a bool throws `InvalidExpectation` (`$expectation` is `match`) instead of failing with `AssertionFailed`

### psr-components/http-message

- `new ServerRequest($method, $uri, $serverParams, $headers, $body, $protocolVersion)` → `new ServerRequest($method, $uri, $headers, $body, $protocolVersion, $serverParams)`, the order `Request` uses: `new ServerRequest('POST', '/users', ['Content-Type' => 'application/json'], $body, serverParams: $_SERVER)`. A call that passed server params third now passes them as headers; name the argument or move it last
- `InvalidReasonPhrase::$reason` → `InvalidReasonPhrase::$phrase`
- `new UploadedFileMoveFailed($reason, $target)` → `new UploadedFileMoveFailed($target, $reason)`; `$target` is `null` when the upload was never available
- `new InvalidUploadedFile($given, $message)` → `new InvalidUploadedFile($given, $reason)`, readable as `InvalidUploadedFile::$reason`
- New: `StreamFailed::$reason`, `UploadedFileMoveFailed::$reason`, `InvalidUri::$reason` and `InvalidHeader::$type`

### psr-components/link

- `Exceptions\UnserializableLink` → `Exceptions\LinkNotWritable`, with the same properties: `catch (UnserializableLink $e)` → `catch (LinkNotWritable $e)`
- `new InvalidLink($reason, $attribute)` → `new InvalidLink($attribute, $reason)`

### psr-components/log

- `Testing\LogRecord` → `Testing\Logged`, with the same properties: `fn (LogRecord $record) => …` → `fn (Logged $record) => …`
- `FakeLogger::records()` → `FakeLogger::logged()`
- `InvalidExpectation::$times` → `InvalidExpectation::$expectation`, which names the argument (`times` or `match`); the constructor is `(string $expectation, string $message)`
- A match closure that returns something other than a bool throws `InvalidExpectation` instead of failing with `AssertionFailed`
- `new Logger($stream)` with something that is neither a path nor an open stream, such as a closed resource, throws `Exceptions\InvalidStream`, a `Psr\Log\InvalidArgumentException`, instead of `StreamNotOpened`: `catch (StreamNotOpened $e)` → `catch (InvalidStream $e)` around such a call. `StreamNotOpened` still reports a path that can't be opened and a read-only stream
- New: `StreamNotOpened::$reason`

### psr-components/simple-cache

- A `FakeSimpleCache::assertWritten()` match closure receives the `Written` record, not the bare value: `fn (array $forecast) => $forecast !== []` → `fn (Written $written) => $written->value !== []`
- `InvalidExpectation::$times` and `InvalidExpectation::$returned` → `InvalidExpectation::$expectation`, which names the argument (`times` or `match`); the constructor is `(string $expectation, string $message)`
- New: `FakeSimpleCache::assertNotWritten()` takes the same optional match as `assertWritten()`, `FakeSimpleCache::deleted()` returns the deleted keys and `FakeSimpleCache::cleared()` the number of clears
- `new InvalidKey($key, $reason, $previous, $advice)` → `new InvalidKey($key, $reason, $previous)`; the message picks its advice
