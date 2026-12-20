<?php

declare(strict_types=1);

namespace PsrComponents\Container\Exceptions;

use Psr\Container\ContainerExceptionInterface;
use RuntimeException;

final class PlanFileNotWritable extends RuntimeException implements ContainerExceptionInterface
{
    /** @internal */
    public function __construct(public readonly string $path, public readonly string $reason)
    {
        parent::__construct(sprintf('Could not write the plan file "%s": %s. Point writePlans() at a path in an existing directory the deployment can write to.', addcslashes($path, "\0..\37\177"), addcslashes($reason, "\0..\37\177")));
    }
}
