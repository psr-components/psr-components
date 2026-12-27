<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use Closure;
use LogicException;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;

final class Tasks
{
    /** @var list<Scope> */
    private static array $scopes = [];

    public static function run(Closure $body): mixed
    {
        return Scope::open(static function (Scope $scope) use ($body): mixed {
            self::$scopes[] = $scope;

            try {
                return $body();
            } finally {
                array_pop(self::$scopes);
                $scope->cancel();
            }
        });
    }

    public static function spawn(Closure $work): Task
    {
        $scope = array_last(self::$scopes) ?? throw new LogicException('Tasks::spawn() runs only inside Tasks::run().');

        return $scope->spawn($work);
    }

    /**
     * @template T
     * @param Closure(): T $work
     * @param ?Closure(): bool $counting
     * @return array{T, int}
     */
    public static function counted(Closure $work, ?Closure $counting = null): array
    {
        return self::run(static function () use ($work, $counting): array {
            $turns = 0;
            $done = false;
            self::spawn(static function () use (&$turns, &$done, $counting): void {
                while (!$done) {
                    if (!$counting instanceof Closure || $counting()) {
                        ++$turns;
                    }

                    Task::pass();
                }
            });

            try {
                $result = $work();
            } finally {
                $done = true;
            }

            return [$result, $turns];
        });
    }

    /**
     * @param array<array-key, Closure(): mixed> $work
     * @return array<array-key, mixed>
     */
    public static function all(array $work): array
    {
        return Scope::all($work);
    }
}
