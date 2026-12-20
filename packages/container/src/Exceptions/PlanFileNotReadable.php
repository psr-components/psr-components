<?php

declare(strict_types=1);

namespace PsrComponents\Container\Exceptions;

use Psr\Container\ContainerExceptionInterface;
use RuntimeException;

final class PlanFileNotReadable extends RuntimeException implements ContainerExceptionInterface
{
    /** @internal */
    public function __construct(public readonly string $path, public readonly string $reason)
    {
        parent::__construct(sprintf('Could not read the plan file "%s": %s. Write it with Container::writePlans() during deployment, or leave out the plans argument.', addcslashes($path, "\0..\37\177"), addcslashes($reason, "\0..\37\177")));
    }
}
