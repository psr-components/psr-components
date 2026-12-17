<?php

declare(strict_types=1);

namespace PsrComponents\Log\Testing;

use Closure;
use Override;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Log\Internal\Escaper;
use PsrComponents\Log\Internal\Interpolator;
use PsrComponents\Log\Internal\LevelMethods;
use PsrComponents\Log\Internal\Normalizer;
use PsrComponents\Log\LogLevel;
use PsrComponents\Log\Testing\Internal\Assertions;
use Stringable;

final class FakeLogger implements LoggerInterface
{
    use LevelMethods;

    /** @var list<LogRecord> */
    private array $records = [];

    public function __construct(private readonly ClockInterface $clock = new SystemClock()) {}

    /** @param array<array-key, mixed> $context */
    #[Override]
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $template = (string) $message;
        $this->records[] = new LogRecord(LogLevel::parse($level), $template, $context, Interpolator::interpolate($template, $context), $this->clock->now());
    }

    /** @return list<LogRecord> */
    public function records(): array
    {
        return $this->records;
    }

    public function reset(): void
    {
        $this->records = [];
    }

    /** @param (Closure(LogRecord): bool)|string|null $match */
    public function assertLogged(LogLevel|string|null $level = null, Closure|string|null $match = null, ?int $times = null): void
    {
        if ($times !== null && $times < 0) {
            throw new InvalidExpectation($times);
        }

        $level = $level === null ? null : LogLevel::parse($level);
        $found = $this->count($level, $match);

        if ($times === null && $found === 0) {
            Assertions::fail('Expected ' . self::article(self::describe($level, $match, false)) . '. ' . $this->recorded());
        }

        if ($times !== null && $found !== $times) {
            Assertions::fail("Expected {$times} " . self::describe($level, $match, $times !== 1) . ", but found {$found}. " . $this->recorded());
        }

        Assertions::pass();
    }

    /** @param (Closure(LogRecord): bool)|string|null $match */
    public function assertNotLogged(LogLevel|string|null $level = null, Closure|string|null $match = null): void
    {
        $level = $level === null ? null : LogLevel::parse($level);
        $found = $this->count($level, $match);

        if ($found !== 0) {
            Assertions::fail('Expected no ' . self::describe($level, $match, true) . ", but found {$found}. " . $this->recorded());
        }

        Assertions::pass();
    }

    public function assertNothingLogged(): void
    {
        if ($this->records !== []) {
            Assertions::fail('Expected nothing to be logged. ' . $this->recorded());
        }

        Assertions::pass();
    }

    /** @param (Closure(LogRecord): bool)|string|null $match */
    private function count(?LogLevel $level, Closure|string|null $match): int
    {
        $found = 0;

        foreach ($this->records as $record) {
            if ($level instanceof LogLevel && $record->level !== $level) {
                continue;
            }

            if (is_string($match) ? $record->template === $match : (!$match instanceof Closure || self::matches($match, $record))) {
                ++$found;
            }
        }

        return $found;
    }

    /** @param Closure(LogRecord): mixed $match */
    private static function matches(Closure $match, LogRecord $record): bool
    {
        $result = $match($record);

        if (!is_bool($result)) {
            Assertions::fail('The match callback must return true or false; it returned ' . get_debug_type($result) . '.');
        }

        return $result;
    }

    private function recorded(): string
    {
        if ($this->records === []) {
            return 'Nothing was logged.';
        }

        $lines = array_map(static function (LogRecord $record): string {
            $line = sprintf('- %s "%s"', $record->level->value, Escaper::line($record->template));

            if ($record->message !== $record->template) {
                $line .= ' (' . Escaper::line($record->message) . ')';
            }

            if ($record->context !== []) {
                $line .= ' ' . json_encode(Normalizer::context($record->context), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            }

            return $line;
        }, $this->records);

        return "Logged:\n" . implode("\n", $lines);
    }

    /** @param (Closure(LogRecord): bool)|string|null $match */
    private static function describe(?LogLevel $level, Closure|string|null $match, bool $plural): string
    {
        $noun = ($level instanceof LogLevel ? $level->value . ' ' : '') . ($plural ? 'records' : 'record');

        return match (true) {
            $match === null => $noun,
            is_string($match) => "{$noun} matching \"{$match}\"",
            default => "{$noun} matching the given callback",
        };
    }

    private static function article(string $phrase): string
    {
        return (in_array($phrase[0], ['a', 'e', 'i', 'o', 'u'], true) ? 'an ' : 'a ') . $phrase;
    }
}
