# Upgrading

This file lists every rename and signature change that needs a change in your code, release by release. [CHANGELOG.md](CHANGELOG.md) has the full history.

## 0.11 to 1.0

### psr-components/http-client

- `events:` → `dispatcher:` in `RetryingClient`, `CircuitBreakingClient`, `ObservedClient` and `Client::resilient()`: `Client::resilient(dispatcher: $dispatcher)`
- `random:` → `randomizer:` in `RetryingClient` and `Client::resilient()`: `Client::resilient(randomizer: new Randomizer(new Mt19937(1)))`
- `clock: null` → leave `clock` out: `clock` is `ClockInterface $clock = new SystemClock()` in `RetryingClient`, `CircuitBreakingClient` and `Client::resilient()`, and no longer accepts null
- `random: null` → leave `randomizer` out: `randomizer` is `Randomizer $randomizer = new Randomizer()` and no longer accepts null
- `CircuitBreakingClient(failures:)` → `CircuitBreakingClient(threshold:)`: `new CircuitBreakingClient($client, threshold: 5)`; `InvalidOption::$option` for it is now `threshold`
- `RetryScheduled::$reason` → `RetryScheduled::$cause`
- `NetworkFailure::sent()` → `NetworkError::$sent`: the enum keeps only its cases; read whether a request may have reached the server from the exception

### psr-components/http-message

- `new ServerRequest($method, $uri, $serverParams, $headers, $body, $protocolVersion)` → `new ServerRequest($method, $uri, $headers, $body, $protocolVersion, $serverParams)`, the order `Request` uses: `new ServerRequest('POST', '/users', ['Content-Type' => 'application/json'], $body, serverParams: $_SERVER)`. A call that passed server params third now passes them as headers; name the argument or move it last
