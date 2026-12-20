@verbatim
## psr-components/log

PSR-3 logging for PHP 8.5. `Logger` writes line or JSON records to a stream and never lets a failed write crash the code that logs, `NullLogger` is a do-nothing default for libraries, and `FakeLogger` asserts on message templates, so a test doesn't break when a context value changes. All three reject levels PSR-3 doesn't define.

### Quickstart

<code-snippet name="Quickstart" lang="php">
use PsrComponents\Log\Format;
use PsrComponents\Log\Logger;
use PsrComponents\Log\LogLevel;

$logger = new Logger('/var/log/app.log', level: LogLevel::Info, format: Format::Json);

$logger->warning('Retrying request in {delay}s', ['delay' => 4]);
</code-snippet>

With no arguments, `new Logger()` writes every level to standard error as lines such as `2026-12-17T07:14:02.123456+00:00 WARNING Retrying request in 4s {"delay":4}`.

### Usage

- In a library, type the parameter `LoggerInterface $logger = new NullLogger()` so logging stays opt-in.
- A level is a `LogLevel` case or its PSR-3 string. Anything else, such as `'WARNING'`, throws `InvalidLogLevel`, from `NullLogger` too and even when the record would be dropped.
- `{key}` placeholders take the context value under `key`. Scalars, `null`, dates, enums, exceptions and `Stringable` objects fill in; arrays and other objects leave the placeholder as it is.
- Line output escapes control characters, and both formats escape Unicode line separators and bidirectional overrides, so a logged value can't forge a log line or reorder text in a terminal.
- Context that JSON can't hold is written as a placeholder such as `[object Foo]` or `"NAN"`. An exception is written as its class, message, code, file and line, without the trace.
- A path that can't be opened, or a stream opened read-only, throws at construction. A stream that fails later, because it was closed or the disk is full, drops records without a warning.
- `Logger` closes a stream it opened from a path and never closes one you passed in.
- Timestamps come from the PSR-20 `clock` argument, `SystemClock` in UTC by default. Pass a `FakeClock` from [psr-components/clock](https://github.com/psr-components/clock) for repeatable output.

### Testing

<code-snippet name="Testing with FakeLogger" lang="php">
use PsrComponents\Log\LogLevel;
use PsrComponents\Log\Testing\FakeLogger;
use PsrComponents\Log\Testing\Logged;

$logger = new FakeLogger();
new UsersApi($logger)->retry(attempt: 2, delay: 4);

$logger->assertLogged(LogLevel::Warning, 'Retrying request in {delay}s', times: 1);
$logger->assertLogged(match: fn(Logged $record): bool => $record->context['delay'] === 4);
$logger->assertNotLogged(LogLevel::Error);
</code-snippet>

`assertLogged()`, `assertNotLogged()` and `assertNothingLogged()` compare a string with the message template, not the interpolated message, and `logged()` returns every `Logged` record.

### Best practices

- Type your code against `Psr\Log\LoggerInterface` rather than psr-components classes, so any PSR-3 implementation can replace this one.
- In tests, use `PsrComponents\Log\Testing\FakeLogger` instead of a mock, and check what your code did with its `assert*()` methods.
- Catch the specific exceptions in `PsrComponents\Log\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
