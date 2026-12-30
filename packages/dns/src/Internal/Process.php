<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Closure;

/** @internal */
final class Process
{
    /** @var (Closure(): (int|false))|null */
    public static ?Closure $source = null;

    public static function id(): int
    {
        return (int) (self::$source ?? getmypid(...))();
    }
}
