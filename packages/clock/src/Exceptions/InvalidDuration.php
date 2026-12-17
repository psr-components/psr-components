<?php

declare(strict_types=1);

namespace PsrComponents\Clock\Exceptions;

use InvalidArgumentException;

final class InvalidDuration extends InvalidArgumentException
{
    public function __construct(
        public readonly float $seconds,
        string $action = 'sleep',
    ) {
        $shown = is_nan($seconds) ? 'NAN' : (string) $seconds;

        parent::__construct(
            "Cannot {$action} for {$shown} seconds: the duration must be a finite number of seconds, zero or greater.",
        );
    }
}
