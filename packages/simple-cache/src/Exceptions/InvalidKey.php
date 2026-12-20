<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Exceptions;

use InvalidArgumentException as BaseInvalidArgument;
use Psr\SimpleCache\InvalidArgumentException;
use Throwable;

final class InvalidKey extends BaseInvalidArgument implements InvalidArgumentException
{
    /** @internal */
    public function __construct(
        public readonly string $key,
        public readonly string $reason,
        ?Throwable $previous = null,
    ) {
        parent::__construct(sprintf(
            'Cache key "%s" %s. %s',
            addcslashes($key, "\0..\37\177"),
            addcslashes($reason, "\0..\37\177"),
            $previous instanceof Throwable ? 'Use a key this pool accepts.' : 'Use a non-empty string key without any of {}()/\\@:, such as "user.42".',
        ), 0, $previous);
    }
}
