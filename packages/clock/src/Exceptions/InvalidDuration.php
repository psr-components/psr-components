<?php

declare(strict_types=1);

namespace PsrComponents\Clock\Exceptions;

use InvalidArgumentException;

final class InvalidDuration extends InvalidArgumentException
{
    public const int MAXIMUM_SECONDS = 9_223_372_036_854;

    public function __construct(
        public readonly float $seconds,
        string $action = 'sleep',
    ) {
        $shown = is_nan($seconds) ? 'NAN' : (string) $seconds;

        parent::__construct(sprintf(
            'Cannot %s for %s seconds: the duration must be a finite number of seconds from 0 to %d.',
            $action,
            $shown,
            self::MAXIMUM_SECONDS,
        ));
    }
}
