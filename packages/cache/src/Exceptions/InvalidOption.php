<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Exceptions;

use InvalidArgumentException as BaseInvalidArgument;
use Psr\Cache\InvalidArgumentException;

final class InvalidOption extends BaseInvalidArgument implements InvalidArgumentException
{
    /** @internal */
    public function __construct(
        public readonly string $option,
        public readonly string $reason,
    ) {
        parent::__construct(sprintf('The %s option %s.', $option, addcslashes($reason, "\0..\37\177")));
    }
}
