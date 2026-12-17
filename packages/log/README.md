# psr-components/log

**A small, strict PSR-3 logger for PHP 8.5.**

## Installation

```bash
composer require psr-components/log
```

## Quickstart

```php
use PsrComponents\Log\NullLogger;

new NullLogger()->info('Nothing happens.');
```

## Core concepts

`LogLevel` lists the eight PSR-3 levels, `LogLevel::Emergency`, `LogLevel::Alert`, `LogLevel::Critical`, `LogLevel::Error`, `LogLevel::Warning`, `LogLevel::Notice`, `LogLevel::Info` and `LogLevel::Debug`; `LogLevel::parse()` reads one and `severity()` orders them. `NullLogger` discards everything; `NullLogger::log()` only checks the level. `Logger` writes each record to a stream as a line (`Format::Line`) or a JSON object (`Format::Json`); `Format` chooses which.

## Testing

`FakeLogger` records every call as a `LogRecord` with `$record->level`, `$record->template`, `$record->context`, `$record->message` and `$record->time`. `FakeLogger::records()` returns them and `FakeLogger::reset()` forgets them. `FakeLogger::assertLogged()`, `FakeLogger::assertNotLogged()` and `FakeLogger::assertNothingLogged()` throw `AssertionFailed` when they fail.

## Errors

- `InvalidLogLevel` is thrown for a level that isn't one of PSR-3's eight; `$exception->level` holds it.
- `InvalidExpectation` is thrown for a negative count; `$exception->times` holds it.
- `StreamNotOpened` is thrown when `Logger` can't open its stream; `$exception->stream` holds the path, or the type of what it got.

## Next steps

- Read the [PSR-3 specification](https://www.php-fig.org/psr/psr-3/).
