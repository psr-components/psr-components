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

final class Writability implements Driver
{
    public static int $asked = 0;

    /** @var list<bool> */
    public static array $script = [];

    /** @var list<int> */
    public static array $pauses = [];

    /** @var list<object> */
    private array $writers = [];

    private int $returned;

    public function __construct(private readonly Driver $inner, private readonly bool $writable, private readonly bool $scripted = false)
    {
        self::$asked = 0;
        self::$script = [];
        self::$pauses = [];
        $this->returned = hrtime(true);
    }

    /** @return array<string, array{Closure(Closure): mixed}> */
    public static function always(): array
    {
        return self::runners(true, 'always writable');
    }

    /** @return array<string, array{Closure(Closure): mixed}> */
    public static function never(): array
    {
        return self::runners(false, 'never writable');
    }

    /** @return array<string, array{Closure(Closure): mixed}> */
    public static function asItsScriptSays(): array
    {
        return self::runners(true, 'writable when its script says so, before it is', true);
    }

    /** @return array<string, array{Closure(Closure): mixed}> */
    private static function runners(bool $writable, string $name, bool $scripted = false): array
    {
        return [
            "{$name} select" => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, new self(new SelectDriver(), $writable, $scripted), Backend::Select)->run($main)],
            "{$name} poll" => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, new self(new PollDriver(), $writable, $scripted), Backend::Poll)->run($main)],
        ];
    }

    #[Override]
    public function watch(mixed $stream, bool $write, object $waiter, bool $blocked = false): void
    {
        if ($write) {
            ++self::$asked;

            if (!$this->scripted || array_shift(self::$script) === true) {
                $this->writers[] = $waiter;

                return;
            }
        }

        $this->inner->watch($stream, $write, $waiter, $blocked);
    }

    #[Override]
    public function unwatch(mixed $stream, bool $write, object $waiter): void
    {
        if ($write && (!$this->scripted || in_array($waiter, $this->writers, true))) {
            $this->writers = array_values(array_filter($this->writers, static fn(object $writer): bool => $writer !== $waiter));

            return;
        }

        $this->inner->unwatch($stream, $write, $waiter);
    }

    #[Override]
    public function watching(): int
    {
        return $this->inner->watching() + \count($this->writers);
    }

    #[Override]
    public function readable(mixed $stream): ?bool
    {
        return $this->inner->readable($stream);
    }

    #[Override]
    public function flagged(mixed $stream): ?bool
    {
        return $this->inner->flagged($stream);
    }

    #[Override]
    public function wait(?int $nanoseconds): array
    {
        try {
            if ($this->writers === [] || !$this->writable) {
                if ($nanoseconds > 0 && $nanoseconds <= 50_000_000 && $this->watching() === 0) {
                    $pause = Paused::milliseconds($nanoseconds, $nanoseconds + hrtime(true) - $this->returned, self::$pauses);

                    if ($pause !== null) {
                        self::$pauses[] = $pause;
                    }
                }

                return $this->inner->wait($nanoseconds);
            }

            $writers = $this->writers;
            $this->writers = [];

            return [...$writers, ...$this->inner->wait(0)];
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
