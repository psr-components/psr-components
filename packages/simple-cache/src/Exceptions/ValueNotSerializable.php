<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Exceptions;

use InvalidArgumentException as BaseInvalidArgument;
use Psr\SimpleCache\InvalidArgumentException;
use Throwable;

final class ValueNotSerializable extends BaseInvalidArgument implements InvalidArgumentException
{
    /** @internal */
    public function __construct(
        public readonly string $key,
        public readonly string $type,
        ?Throwable $previous = null,
    ) {
        parent::__construct(sprintf('Cannot cache "%s": it holds %s, which cannot be serialized. Cache plain data instead, such as an array or a value object without closures or resources.', addcslashes($key, "\0..\37\177"), $type), 0, $previous);
    }
}
