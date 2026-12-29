<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Exceptions;

use InvalidArgumentException;
use PsrComponents\Dns\ResolverExceptionInterface;

final class InvalidName extends InvalidArgumentException implements ResolverExceptionInterface
{
    public function __construct(public readonly string $name, public readonly string $reason)
    {
        parent::__construct(sprintf('The name %s cannot be looked up: it %s. Pass a valid DNS name.', addcslashes($name, "\0..\37\177"), $reason));
    }
}
