<?php

declare(strict_types=1);

namespace PsrComponents\Clock\Exceptions;

use InvalidArgumentException;
use PsrComponents\Clock\Operation;

final class InvalidDuration extends InvalidArgumentException
{
    public const int MAXIMUM_SECONDS = 9_223_372_036_854;

    public function __construct(
        public readonly float $seconds,
        public readonly Operation $operation = Operation::Sleep,
    ) {
        parent::__construct(sprintf(
            'Cannot %s %s seconds. Pass a finite number of seconds from 0 to %d.',
            match ($operation) {
                Operation::Sleep => 'sleep for',
                Operation::Wait => 'wait for',
                Operation::Advance => 'advance the clock by',
                Operation::Expect => 'expect a sleep of',
            },
            is_nan($seconds) ? 'NAN' : (string) $seconds,
            self::MAXIMUM_SECONDS,
        ));
    }
}
