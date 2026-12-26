<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use Throwable;

final class Dropping
{
    /** @return Closure(): void */
    public static function scope(Throwable $first, Throwable $dropped): Closure
    {
        return static function () use ($first, $dropped): void {
            Scope::open(static function (Scope $scope) use ($first, $dropped): void {
                $scope->spawn(static function () use ($dropped): never {
                    try {
                        Task::sleep(10);
                    } finally {
                        throw $dropped;
                    }
                });
                $scope->spawn(static function () use ($first): never {
                    Task::pass();

                    throw $first;
                });
            });
        };
    }

    /** @return array<string, string> */
    public static function unrelated(): array
    {
        $work = [];

        foreach (['a', 'b', 'c'] as $letter) {
            $work[$letter] = static function () use ($letter): string {
                Task::pass();

                return $letter;
            };
        }

        return Scope::all($work);
    }
}
