<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Exceptions;

use InvalidArgumentException as BaseInvalidArgument;
use Psr\Cache\InvalidArgumentException;

final class InvalidKey extends BaseInvalidArgument implements InvalidArgumentException
{
    /** @internal */
    public function __construct(
        public readonly string $key,
        public readonly string $reason,
    ) {
        parent::__construct(sprintf('Cache key "%s" %s. Use a non-empty key without any of {}()/\\@:, such as "user.42".', addcslashes($key, "\0..\37\177"), addcslashes($reason, "\0..\37\177")));
    }
}
