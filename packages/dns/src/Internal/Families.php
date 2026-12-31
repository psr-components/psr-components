<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Closure;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use Throwable;

/** @internal */
final class Families
{
    public const float DELAY = 0.05;

    /**
     * @param Closure(): (Outcome|Throwable) $four
     * @param Closure(): (Outcome|Throwable) $six
     *
     * @return array{Outcome, Outcome}
     */
    public static function ask(Closure $four, Closure $six): array
    {
        return Scope::open(static function (Scope $scope) use ($four, $six): array {
            $a = $scope->spawn($four);
            $aaaa = $scope->spawn($six);
            $answer = self::outcome($a->await());

            if ($answer->records !== [] && !$aaaa->done && !self::inTime($aaaa)) {
                $aaaa->cancel();

                return [$answer, new Outcome($answer->name, 28, null)];
            }

            return [$answer, self::outcome($aaaa->await())];
        });
    }

    /** @param Task<Outcome|Throwable> $aaaa */
    private static function inTime(Task $aaaa): bool
    {
        try {
            Scope::open(static fn(): Outcome|Throwable => $aaaa->await(), timeout: self::DELAY);
        } catch (TimedOut) {
            return $aaaa->done;
        }

        return true;
    }

    private static function outcome(Outcome|Throwable $outcome): Outcome
    {
        return $outcome instanceof Throwable ? throw $outcome : $outcome;
    }
}
