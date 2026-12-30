# psr-components/log

PSR-3 logging for PHP 8.5. `Logger` writes line or JSON records to a stream and never lets a failed write crash the code that logs, `NullLogger` is a do-nothing default for libraries, and `FakeLogger` asserts on message templates, so a test doesn't break when a context value changes. All three reject levels PSR-3 doesn't define. `Logger` is faster than monolog on every benchmark ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#log)).

## Installation

```bash
composer require psr-components/log
```

## Quickstart

```php
use PsrComponents\Log\Format;
use PsrComponents\Log\Logger;
use PsrComponents\Log\LogLevel;

$logger = new Logger('/var/log/app.log', level: LogLevel::Info, format: Format::Json);

$logger->warning('Retrying request in {delay}s', ['delay' => 4]);
```

With no arguments, `new Logger()` writes every level to standard error as lines such as `2026-12-17T07:14:02.123456+00:00 WARNING Retrying request in 4s {"delay":4}`.

## Usage

- In a library, type the parameter `LoggerInterface $logger = new NullLogger()` so logging stays opt-in.
- A level is a `LogLevel` case or its PSR-3 string. Anything else, such as `'WARNING'`, throws `InvalidLogLevel`, from `NullLogger` too and even when the record would be dropped.
- `{key}` placeholders take the context value under `key`. Scalars, `null`, dates, enums, exceptions and `Stringable` objects fill in; arrays and other objects leave the placeholder as it is.
- Line output escapes control characters, and both formats escape Unicode line separators and bidirectional overrides, so a logged value can't forge a log line or reorder text in a terminal.
- Context that JSON can't hold is written as a placeholder such as `[object Foo]` or `"NAN"`. An exception is written as its class, message, code, file and line, without the trace.
- A path that can't be opened, or a stream opened read-only, throws at construction. A stream that fails later, because it was closed or the disk is full, drops records without a warning.
- `Logger` closes a stream it opened from a path and never closes one you passed in.
- Timestamps come from the PSR-20 `clock` argument, `SystemClock` in UTC by default. Pass a `FakeClock` from [psr-components/clock](https://github.com/psr-components/clock) for repeatable output.

## Testing

```php
use PsrComponents\Log\LogLevel;
use PsrComponents\Log\Testing\FakeLogger;
use PsrComponents\Log\Testing\Logged;

$logger = new FakeLogger();
new UsersApi($logger)->retry(attempt: 2, delay: 4);

$logger->assertLogged(LogLevel::Warning, 'Retrying request in {delay}s', times: 1);
$logger->assertLogged(match: fn(Logged $record): bool => $record->context['delay'] === 4);
$logger->assertNotLogged(LogLevel::Error);
```

`assertLogged()`, `assertNotLogged()` and `assertNothingLogged()` compare a string with the message template, not the interpolated message, and `logged()` returns every `Logged` record.

## Errors

| Exception         | Thrown when                                                 |
| ----------------- | ----------------------------------------------------------- |
| `InvalidLogLevel` | a level isn't one of PSR-3's eight                          |
| `InvalidStream`   | `Logger` gets something other than a path or an open stream |
| `StreamNotOpened` | `Logger` can't open its path, or gets a read-only stream    |

`InvalidLogLevel` and `InvalidStream` extend `Psr\Log\InvalidArgumentException` and `StreamNotOpened` extends `RuntimeException`. A failed fake assertion throws `Testing\AssertionFailed`, an `AssertionError`, and a negative count or a closure that doesn't return a bool throws `Testing\InvalidExpectation`.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/log/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
