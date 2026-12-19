<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Exceptions;

use InvalidArgumentException as BaseInvalidArgument;
use Psr\SimpleCache\InvalidArgumentException;
use Throwable;

final class InvalidKey extends BaseInvalidArgument implements InvalidArgumentException
{
    public function __construct(
        public readonly string $key,
        public readonly string $reason,
        ?Throwable $previous = null,
        string $advice = 'Use a non-empty key without any of {}()/\\@:, such as "user.42".',
    ) {
        parent::__construct(sprintf('Cache key "%s" %s. %s', addcslashes($key, "\0..\37\177"), $reason, $advice), 0, $previous);
    }
}
