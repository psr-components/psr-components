<?php

declare(strict_types=1);

namespace PsrComponents\Clock\Internal;

use PsrComponents\Clock\Exceptions\InvalidDuration;
use PsrComponents\Clock\Operation;

/**
 * @internal
 */
final class Duration
{
    public static function seconds(float|int $seconds, Operation $operation): float
    {
        $seconds = (float) $seconds;

        if (!is_finite($seconds) || $seconds < 0.0 || $seconds > (float) InvalidDuration::MAXIMUM_SECONDS) {
            throw new InvalidDuration($seconds, $operation);
        }

        return $seconds;
    }
}
