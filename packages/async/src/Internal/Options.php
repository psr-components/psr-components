<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use PsrComponents\Async\Exceptions\InvalidOption;

/** @internal */
final class Options
{
    public const int LONGEST = 9_223_372_036;

    public static function nanoseconds(string $option, float|int $seconds): int
    {
        if (is_int($seconds)) {
            if ($seconds >= 0 && $seconds <= self::LONGEST) {
                return $seconds * 1_000_000_000;
            }
        } elseif ($seconds >= 0.0 && $seconds <= (float) self::LONGEST) {
            return (int) round($seconds * 1_000_000_000.0);
        }

        throw new InvalidOption($option, sprintf('must be a finite number of seconds from 0 to %d, not %s', self::LONGEST, var_export($seconds, true)));
    }
}
