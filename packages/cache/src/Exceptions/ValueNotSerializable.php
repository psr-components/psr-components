<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Exceptions;

use InvalidArgumentException as BaseInvalidArgument;
use Psr\Cache\InvalidArgumentException;

final class ValueNotSerializable extends BaseInvalidArgument implements InvalidArgumentException
{
    public function __construct(
        public readonly string $key,
        public readonly string $type,
    ) {
        parent::__construct(sprintf('Cannot cache "%s": it holds %s, which cannot be serialized. Cache plain data instead, such as an array or a value object without closures or resources.', addcslashes($key, "\0..\37\177"), $type));
    }
}
