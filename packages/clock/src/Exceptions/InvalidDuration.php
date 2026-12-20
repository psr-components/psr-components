<?php

declare(strict_types=1);

namespace PsrComponents\Clock\Exceptions;

use InvalidArgumentException;

final class InvalidDuration extends InvalidArgumentException
{
    public const int MAXIMUM_SECONDS = 9_223_372_036_854;

    /** @internal */
    public function __construct(public readonly float $seconds)
    {
        parent::__construct(sprintf(
            '%s seconds is not a valid duration. Pass a finite number of seconds from 0 to %d.',
            is_nan($seconds) ? 'NAN' : (string) $seconds,
            self::MAXIMUM_SECONDS,
        ));
    }
}
