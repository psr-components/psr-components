<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use Override;
use PsrComponents\Async\Backend;
use PsrComponents\Async\Internal\Driver;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Operations;
use PsrComponents\Async\Internal\PollDriver;
use PsrComponents\Async\Internal\SelectDriver;

final class Readability implements Driver
{
    public static int $asked = 0;

    public static int $questions = 0;

    /** @var list<bool> */
    public static array $script = [];

    /** @var list<int> */
    public static array $pauses = [];

    public static int $flaggings = 0;

    /** @var list<?bool> */
    public static array $flags = [];

    /** @var list<bool> */
    public static array $answers = [];

    private ?object $early = null;

    private bool $wokeEarly = false;

    private int $returned;

    /**
     * @param list<bool> $script
     * @param list<?bool> $flags
     * @param list<bool> $answers
     */
    public function __construct(private readonly Driver $inner, array $script, array $flags = [], array $answers = [])
    {
        self::$asked = 0;
        self::$questions = 0;
        self::$script = $script;
        self::$pauses = [];
        self::$flaggings = 0;
        self::$flags = $flags;
        self::$answers = $answers;
        $this->returned = hrtime(true);
    }

    /** @return array<string, array{Closure(Closure): mixed}> */
    public static function asTheSystemSays(): array
    {
        return self::runners([], 'as the system says');
    }

    /** @return array<string, array{Closure(Closure): mixed}> */
    public static function onceBeforeAnythingIsThere(): array
    {
        return self::runners([true], 'readable once before anything is there');
    }

    /** @return array<string, array{Closure(Closure): mixed}> */
    public static function emptyThenSaying(?bool $flag): array
    {
        return self::runners([true], 'readable once before anything is there, then ' . self::said($flag), [$flag]);
    }

    /** @return array<string, array{Closure(Closure): mixed}> */
    public static function saying(?bool $flag): array
    {
        return self::runners([], self::said($flag), [$flag]);
    }

    /** @return array<string, array{Closure(Closure): mixed}> */
    public static function readableWithNothingToRead(): array
    {
        return self::runners([], 'the driver saying once that the socket is readable now', [], [true]);
    }

    /**
     * @param list<bool> $script
     * @param list<?bool> $flags
     * @param list<bool> $answers
     *
     * @return array<string, array{Closure(Closure): mixed}>
     */
    private static function runners(array $script, string $name, array $flags = [], array $answers = []): array
    {
        return [
            "{$name} select" => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, new self(new SelectDriver(), $script, $flags, $answers), Backend::Select)->run($main)],
            "{$name} poll" => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, new self(new PollDriver(), $script, $flags, $answers), Backend::Poll)->run($main)],
        ];
    }

    private static function said(?bool $flag): string
    {
        return match ($flag) {
            true => 'the driver saying it saw an error',
            false => 'the driver saying it saw no error',
            null => 'the driver saying it cannot tell',
        };
    }

    #[Override]
    public function watch(mixed $stream, bool $write, object $waiter, bool $blocked = false): void
    {
        if (!$write) {
            ++self::$asked;

            if (array_shift(self::$script) === true) {
                $this->early = $waiter;

                return;
            }
        }

        $this->inner->watch($stream, $write, $waiter, $blocked);
    }

    #[Override]
    public function unwatch(mixed $stream, bool $write, object $waiter): void
    {
        if ($this->early === $waiter) {
            $this->early = null;

            return;
        }

        $this->inner->unwatch($stream, $write, $waiter);
    }

    #[Override]
    public function watching(): int
    {
        return $this->inner->watching() + ($this->early === null ? 0 : 1);
    }

    #[Override]
    public function readable(mixed $stream): ?bool
    {
        ++self::$questions;

        if (self::$answers !== []) {
            return array_shift(self::$answers);
        }

        return $this->inner->readable($stream);
    }

    #[Override]
    public function flagged(mixed $stream): ?bool
    {
        ++self::$flaggings;

        if (self::$flags !== []) {
            return array_shift(self::$flags);
        }

        return $this->wokeEarly ? null : $this->inner->flagged($stream);
    }

    #[Override]
    public function wait(?int $nanoseconds): array
    {
        $early = $this->early;

        try {
            $this->wokeEarly = $early !== null;

            if ($early === null) {
                if ($nanoseconds > 0 && $nanoseconds <= 50_000_000 && $this->inner->watching() === 0) {
                    $pause = Paused::milliseconds($nanoseconds, $nanoseconds + hrtime(true) - $this->returned, self::$pauses);

                    if ($pause !== null) {
                        self::$pauses[] = $pause;
                    }
                }

                return $this->inner->wait($nanoseconds);
            }

            $this->early = null;

            return [$early, ...$this->inner->wait(0)];
        } finally {
            $this->returned = hrtime(true);
        }
    }

    #[Override]
    public function operations(): Operations
    {
        return $this->inner->operations();
    }
}
