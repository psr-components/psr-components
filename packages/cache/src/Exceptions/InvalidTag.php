<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Exceptions;

use InvalidArgumentException as BaseInvalidArgument;
use Psr\Cache\InvalidArgumentException;

final class InvalidTag extends BaseInvalidArgument implements InvalidArgumentException
{
    /** @internal */
    public function __construct(
        public readonly string $tag,
        public readonly string $reason,
    ) {
        parent::__construct(sprintf('Cache tag "%s" %s. Use a non-empty tag without any of {}()/\\@:, such as "users".', addcslashes($tag, "\0..\37\177"), addcslashes($reason, "\0..\37\177")));
    }
}
