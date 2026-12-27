<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Closure;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Runtime;
use PsrComponents\Http\Client\Exceptions\InvalidOption;

/**
 * @internal
 */
final class Runner
{
    private static ?Runtime $runtime = null;

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function run(Closure $work): mixed
    {
        if (Runtime::running()) {
            return $work();
        }

        try {
            return (self::$runtime ??= new Runtime())->run($work);
        } catch (ForeignSuspension) {
            throw new InvalidOption('client', 'is a client whose request ran code that suspends its Fiber itself, such as a redirect policy, an event listener or a stream that calls Fiber::suspend(), so the request cannot finish. Make that code wait through psr-components/async (Task::sleep(), Io or a Condition) instead');
        }
    }
}
