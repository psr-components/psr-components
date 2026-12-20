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

    /** @var list<Logged> */
    private array $logged = [];

    public function __construct(private readonly ClockInterface $clock = new SystemClock()) {}

    /** @param array<array-key, mixed> $context */
    #[Override]
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $template = (string) $message;
        $this->logged[] = new Logged(LogLevel::parse($level), $template, $context, Interpolator::interpolate($template, $context), $this->clock->now());
    }

    /** @return list<Logged> */
    public function logged(): array
    {
        return $this->logged;
    }

    public function reset(): void
    {
        $this->logged = [];
    }

    /** @param (Closure(Logged): bool)|string|null $match */
    public function assertLogged(LogLevel|string|null $level = null, Closure|string|null $match = null, ?int $times = null): void
    {
        if ($times !== null && $times < 0) {
            throw new InvalidExpectation('times', "The expected number of log records must be zero or greater; got {$times}.");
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

    /** @param (Closure(Logged): bool)|string|null $match */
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
        if ($this->logged !== []) {
            Assertions::fail('Expected nothing to be logged. ' . $this->recorded());
        }

        Assertions::pass();
    }

    /** @param (Closure(Logged): bool)|string|null $match */
    private function count(?LogLevel $level, Closure|string|null $match): int
    {
        $found = 0;

        foreach ($this->logged as $record) {
            if ($level instanceof LogLevel && $record->level !== $level) {
                continue;
            }

            if (is_string($match) ? $record->template === $match : (!$match instanceof Closure || self::matches($match, $record))) {
                ++$found;
            }
        }

        return $found;
    }

    /** @param Closure(Logged): mixed $match */
    private static function matches(Closure $match, Logged $record): bool
    {
        $result = $match($record);

        if (!is_bool($result)) {
            throw new InvalidExpectation('match', 'The match callback must return true or false; it returned ' . get_debug_type($result) . '.');
        }

        return $result;
    }

    private function recorded(): string
    {
        if ($this->logged === []) {
            return 'Nothing was logged.';
        }

        $lines = array_map(static function (Logged $record): string {
            $line = sprintf('- %s "%s"', $record->level->value, Escaper::line($record->template));

            if ($record->message !== $record->template) {
                $line .= ' (' . Escaper::line($record->message) . ')';
            }

            if ($record->context !== []) {
                $line .= ' ' . json_encode(Normalizer::context($record->context), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            }

            return $line;
        }, $this->logged);

        return "Logged:\n" . implode("\n", $lines);
    }

    /** @param (Closure(Logged): bool)|string|null $match */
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
