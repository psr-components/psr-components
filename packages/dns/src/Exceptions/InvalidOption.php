<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Exceptions;

use InvalidArgumentException;
use PsrComponents\Dns\ResolverExceptionInterface;

final class InvalidOption extends InvalidArgumentException implements ResolverExceptionInterface
{
    public function __construct(public readonly string $option, public readonly string $reason)
    {
        parent::__construct(sprintf('The %s option is wrong: it %s. Fix the argument and try again.', $option, $reason));
    }
}
