<?php

declare(strict_types=1);

namespace PsrComponents\Container\Exceptions;

use LogicException;
use Psr\Container\ContainerExceptionInterface;

final class InvalidDefinition extends LogicException implements ContainerExceptionInterface
{
    public function __construct(public readonly string $id, public readonly string $reason)
    {
        parent::__construct(sprintf('Definition "%s" %s', addcslashes($id, "\0..\37\177"), addcslashes($reason, "\0..\37\177")));
    }
}
