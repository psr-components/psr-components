# psr-components/log

**A small, strict PSR-3 logger for PHP 8.5, with line and JSON output and a fake that asserts on message templates.**

An SDK shouldn't decide where its logs go: it accepts whatever `LoggerInterface` the app hands it and logs through that. What the SDK needs from a logging package is a do-nothing default, a fake to prove in tests that it logs the right things, and, for CLI tools and debugging, a logger that writes somewhere useful. This package is those three: `NullLogger`, `FakeLogger` and `Logger`. All three reject levels PSR-3 doesn't define, `Logger` never lets a log call crash the code it's observing, and `FakeLogger` asserts on the message template, so a test doesn't break when a value in the context changes.

It's part of [psr-components](https://github.com/psr-components/psr-components), a suite of lightning-fast PSR implementations for modern PHP applications.

- [Installation](#installation)
- [Quickstart](#quickstart)
- [Core concepts](#core-concepts)
- [Testing](#testing)
- [Errors](#errors)
- [Next steps](#next-steps)

## Installation

```bash
composer require psr-components/log
```

Requires PHP 8.5 or newer. The package depends on `psr/log`, `psr/clock` and `psr-components/clock`, and declares `psr/log-implementation`, so libraries that ask for "any PSR-3 implementation" accept it.

## Quickstart

Default to `NullLogger` in an SDK, so logging is opt-in:

```php
use Psr\Log\LoggerInterface;
use PsrComponents\Log\NullLogger;

final readonly class UsersApi
{
    public function __construct(private LoggerInterface $logger = new NullLogger()) {}

    public function retry(int $attempt, int $delay): void
    {
        $this->logger->warning('Retrying request in {delay}s (attempt {attempt})', ['delay' => $delay, 'attempt' => $attempt]);
    }
}
```

In a CLI tool, `new Logger()` writes lines to standard error:

```php
use PsrComponents\Log\Logger;

$api = new UsersApi(new Logger());
$api->retry(2, 4);
```

```text
2026-12-17T07:14:02.123456+00:00 WARNING Retrying request in 4s (attempt 2) {"delay":4,"attempt":2}
```

## Core concepts

### Levels

`LogLevel` is an enum of PSR-3's eight levels, from most to least severe: `LogLevel::Emergency`, `LogLevel::Alert`, `LogLevel::Critical`, `LogLevel::Error`, `LogLevel::Warning`, `LogLevel::Notice`, `LogLevel::Info` and `LogLevel::Debug`. Each case's value is the PSR-3 string, so `LogLevel::Warning->value` is `'warning'`. `LogLevel::parse()` accepts a case or one of those strings, and `severity()` returns 0 for `Emergency` through 7 for `Debug`.

Every logger in this package checks the level of every call, including `NullLogger::log()`, and throws `InvalidLogLevel` for anything else, such as `'WARNING'` or `'fatal'`. `Logger` checks before it filters, so a bad level fails even when the record would have been dropped.

### Writing records

`Logger` takes four named arguments, all optional:

| Argument | Default | Meaning |
| --- | --- | --- |
| `stream` | `'php://stderr'` | a path, opened for appending, or an open stream resource |
| `level` | `LogLevel::Debug` | the least severe level to write, as a `LogLevel` or its PSR-3 string such as `'warning'` or `Psr\Log\LogLevel::WARNING`; less severe records are dropped |
| `format` | `Format::Line` | `Format::Line` or `Format::Json` |
| `clock` | `new SystemClock()` | the PSR-20 clock that timestamps each record |

`Format` picks one record per line, in one of two shapes:

```text
2026-12-17T07:14:02.123456+00:00 WARNING Retrying in 2s {"delay":2}
{"time":"2026-12-17T07:14:02.123456+00:00","level":"warning","message":"Retrying in 2s","context":{"delay":2}}
```

The line format leaves the context out when it's empty. It escapes line breaks, tabs and other control characters as `\n`, `\r`, `\t` and `\x1b`, and it writes C1 controls, Unicode line and paragraph separators, and bidirectional overrides as `\u` escapes, so a value can't start a fake log line, send escape codes to a terminal or reorder the text on screen. JSON output escapes the same Unicode characters. Both formats write context that JSON can't hold as readable placeholders instead of failing: `[resource (stream)]`, `[object Foo]`, `"NAN"`, and `[...]` past eight levels of nesting. An exception, under `exception` or any other key, becomes its class, message, code, file and line, without the trace. An object whose `__toString()` or `jsonSerialize()` throws is written as `[object Foo]`, and its placeholder stays unfilled.

The context is always written as a JSON object, even when you pass a list. A stream you pass in must be open for writing; a read-only one throws `StreamNotOpened`, and anything that is neither a path nor an open stream throws `InvalidStream`. `Logger` closes a stream it opened itself and never closes one you passed in, and a clone of a `Logger` that opened a path opens that path again, so it keeps writing after the original is gone. If the stream stops working after construction, because it was closed or its disk is full, later records are dropped without a warning: a log call never crashes the code that makes it.

### Placeholders

Messages follow PSR-3 interpolation: `{key}` is replaced by the context value under `key`, where a key uses letters, digits, `_` and `.`. Strings and numbers are inserted as they are, `true` and `false` as words, `null` as nothing, dates in RFC 3339 with microseconds, enums as their value or name, exceptions as `Class: message`, and other objects with `__toString()` as that string. A placeholder whose value is an array or another object, or that has no value, stays as it is.

### Timestamps

Every record's time comes from the PSR-20 clock you pass, `SystemClock` in UTC by default. Pass a `FakeClock` from psr-components/clock, and the output is the same on every run.

### Performance

The benchmarks compare `Logger` with monolog's `StreamHandler` and `PsrLogMessageProcessor`, writing to `/dev/null` with one placeholder and one context value. CI fails a change that makes psr-components take more than 1.10 times monolog's time on any of them. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, Linux on Apple silicon), on 2026-12-17:

| Operation | psr-components | Monolog |
|---|---|---|
| Write a line record | 1.80 μs | 3.19 μs |
| Write a JSON record | 1.66 μs | 2.84 μs |
| Drop a record below the minimum level | 0.15 μs | 0.52 μs |

## Testing

`FakeLogger` records every call as a `Logged` record and asserts on them. Pass it where your code expects a logger:

```php
use PsrComponents\Log\LogLevel;
use PsrComponents\Log\Testing\FakeLogger;
use PsrComponents\Log\Testing\Logged;

it('logs each retry', function (): void {
    $logger = new FakeLogger();
    $api = new UsersApi($logger);

    $api->retry(1, 2);
    $api->retry(2, 4);

    $logger->assertLogged(LogLevel::Warning, 'Retrying request in {delay}s (attempt {attempt})', times: 2);
    $logger->assertLogged(match: fn(Logged $record): bool => $record->context['delay'] === 4);
    $logger->assertNotLogged(LogLevel::Error);
});
```

`FakeLogger::assertLogged()` takes three optional arguments: a level (a `LogLevel` or its string), a match, and a count. A string match is compared with the message template, not the interpolated message, so `'Retrying request in {delay}s (attempt {attempt})'` matches and `'Retrying request in 4s (attempt 2)'` doesn't. A closure receives each `Logged` record and returns `true` for a match; any return value other than `true` or `false` throws `InvalidExpectation`, so a `preg_match()` result can't make `assertNotLogged()` pass by accident. With a count, the assertion wants exactly that many matching records. `FakeLogger::assertNotLogged()` takes the same level and match, and `FakeLogger::assertNothingLogged()` wants no records at all.

A failed assertion throws `AssertionFailed`, which PHPUnit and Pest report as a test failure, and lists every record so you can see what was logged instead:

```text
Expected a warning record matching "Retrying in 2s". Logged:
- warning "Retrying in {delay}s" (Retrying in 2s) {"delay":2}
```

A passing assertion counts as an assertion when PHPUnit is loaded, so a test that only uses the fake isn't flagged as risky.

Each `Logged` record has `Logged::$level`, `Logged::$template`, `Logged::$context`, `Logged::$message` (interpolated) and `Logged::$time`, from the clock you gave `FakeLogger`. `FakeLogger::logged()` returns them in order and `FakeLogger::reset()` forgets them. `FakeLogger` runs the same conformance tests as `Logger`, so it fills placeholders and rejects levels exactly as `Logger` does.

## Errors

| Exception | Extends | Thrown when | Context |
| --- | --- | --- | --- |
| `InvalidLogLevel` | `Psr\Log\InvalidArgumentException` | a level isn't one of PSR-3's eight | `InvalidLogLevel::$level`: the value, or its type when it isn't a string |
| `StreamNotOpened` | `RuntimeException` | `Logger` can't open its path, or gets a stream open for reading only | `StreamNotOpened::$stream`: the path or the stream's URI; `StreamNotOpened::$reason`: why |
| `InvalidStream` | `Psr\Log\InvalidArgumentException` | `Logger` gets something other than a path or an open stream resource, such as a closed one | `InvalidStream::$type`: the type of what it got |
| `InvalidExpectation` | `InvalidArgumentException` | a fake assertion gets a negative count, or its closure returns something other than a bool | `InvalidExpectation::$expectation`: `times` or `match` |
| `AssertionFailed` | `AssertionError` | a fake assertion fails | the message lists every record |

`InvalidLogLevel`, `StreamNotOpened` and `InvalidStream` live in `PsrComponents\Log\Exceptions`; `InvalidExpectation` and `AssertionFailed` live in `PsrComponents\Log\Testing`. A failed write is never an exception. The package throws the exceptions in `PsrComponents\Log\Exceptions` itself, so their constructors are marked `@internal` and aren't part of the public API.

## Next steps

- Read the [PSR-3 specification](https://www.php-fig.org/psr/psr-3/) for the full interface contract.
- Read the [clock README](https://github.com/psr-components/clock) for `FakeClock`, which makes log timestamps deterministic.
- Read the [psr-components overview](https://github.com/psr-components/psr-components) for the rest of the suite.
- Read the [changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) for what each release changed.
- Report problems or ask questions in the [monorepo issue tracker](https://github.com/psr-components/psr-components/issues), and report a security vulnerability privately as the [security policy](https://github.com/psr-components/psr-components/security/policy) describes.

---

Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE), at your option.
