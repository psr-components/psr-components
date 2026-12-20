# Upgrading

This file lists every rename and signature change that needs a change in your code, release by release. [CHANGELOG.md](CHANGELOG.md) has the full history.

## 0.11 to 1.0

### psr-components/cache

- `Testing\Saved` → `Testing\Cached`, with the same properties
- `FakeCache::saved()` → `FakeCache::cached()`
- A `FakeCache::assertCached()` match closure receives the `Cached` record, not the bare value: `fn (mixed $value) => $value === 'abc'` → `fn (Cached $cached) => $cached->value === 'abc'`
- `InvalidExpectation::$times` and `InvalidExpectation::$returned` → `InvalidExpectation::$expectation`, which names the argument (`times` or `match`); the constructor is `(string $expectation, string $message)`
- New: `FakeCache::assertNotCached()` takes the same optional match as `assertCached()`, and `FakeCache::invalidated()` returns the invalidated tags

### psr-components/clock

- `FakeClock::$sleeps` → `FakeClock::slept()`: `$clock->slept()` returns the same list of seconds
- `FakeClock::assertNeverSlept()` → `FakeClock::assertNothingSlept()`
- `InvalidExpectation::$times` → `InvalidExpectation::$expectation`, which names the argument (`times` or `match`); the constructor is `(string $expectation, string $message)`
- A match closure that returns something other than a bool throws `InvalidExpectation`; it used to count as no match, so `assertNotSlept(fn ($s) => 1)` passed
- New: `FakeClock::reset()` forgets the recorded sleeps and keeps the current time

### psr-components/container

- `InvalidExpectation::$times` → `InvalidExpectation::$expectation` (`times`); the constructor is `(string $expectation, string $message)`

### psr-components/event-dispatcher

- A match closure that returns something other than a bool throws `InvalidExpectation` (`$expectation` is `match`) instead of failing with `AssertionFailed`

### psr-components/http-client

- `events:` → `dispatcher:` in `RetryingClient`, `CircuitBreakingClient`, `ObservedClient` and `Client::resilient()`: `Client::resilient(dispatcher: $dispatcher)`
- `random:` → `randomizer:` in `RetryingClient` and `Client::resilient()`: `Client::resilient(randomizer: new Randomizer(new Mt19937(1)))`
- `clock: null` → leave `clock` out: `clock` is `ClockInterface $clock = new SystemClock()` in `RetryingClient`, `CircuitBreakingClient` and `Client::resilient()`, and no longer accepts null
- `random: null` → leave `randomizer` out: `randomizer` is `Randomizer $randomizer = new Randomizer()` and no longer accepts null
- `CircuitBreakingClient(failures:)` → `CircuitBreakingClient(threshold:)`: `new CircuitBreakingClient($client, threshold: 5)`; `InvalidOption::$option` for it is now `threshold`
- `RetryScheduled::$reason` → `RetryScheduled::$cause`
- `NetworkFailure::sent()` → `NetworkError::$sent`: the enum keeps only its cases; read whether a request may have reached the server from the exception
- A `FakeClient` match closure that returns something other than a bool throws `InvalidExpectation` (`$expectation` is `match`) instead of failing with `AssertionFailed`

### psr-components/http-handlers

- A match closure that returns something other than a bool throws `InvalidExpectation` (`$expectation` is `match`) instead of failing with `AssertionFailed`

### psr-components/http-message

- `new ServerRequest($method, $uri, $serverParams, $headers, $body, $protocolVersion)` → `new ServerRequest($method, $uri, $headers, $body, $protocolVersion, $serverParams)`, the order `Request` uses: `new ServerRequest('POST', '/users', ['Content-Type' => 'application/json'], $body, serverParams: $_SERVER)`. A call that passed server params third now passes them as headers; name the argument or move it last

### psr-components/log

- `Testing\LogRecord` → `Testing\Logged`, with the same properties: `fn (LogRecord $record) => …` → `fn (Logged $record) => …`
- `FakeLogger::records()` → `FakeLogger::logged()`
- `InvalidExpectation::$times` → `InvalidExpectation::$expectation`, which names the argument (`times` or `match`); the constructor is `(string $expectation, string $message)`
- A match closure that returns something other than a bool throws `InvalidExpectation` instead of failing with `AssertionFailed`

### psr-components/simple-cache

- A `FakeSimpleCache::assertWritten()` match closure receives the `Written` record, not the bare value: `fn (array $forecast) => $forecast !== []` → `fn (Written $written) => $written->value !== []`
- `InvalidExpectation::$times` and `InvalidExpectation::$returned` → `InvalidExpectation::$expectation`, which names the argument (`times` or `match`); the constructor is `(string $expectation, string $message)`
- New: `FakeSimpleCache::assertNotWritten()` takes the same optional match as `assertWritten()`, `FakeSimpleCache::deleted()` returns the deleted keys and `FakeSimpleCache::cleared()` the number of clears
