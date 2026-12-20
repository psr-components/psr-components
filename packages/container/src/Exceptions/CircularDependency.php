<?php

declare(strict_types=1);

namespace PsrComponents\Container\Exceptions;

use Psr\Container\ContainerExceptionInterface;
use RuntimeException;

final class CircularDependency extends RuntimeException implements ContainerExceptionInterface
{
    /**
     * @internal
     * @param list<string> $cycle
     */
    public function __construct(public readonly array $cycle)
    {
        parent::__construct(sprintf(
            'Circular dependency: %s. Break the cycle by making one of these services lazy, with #[Lazy] or new Lazy(...), or by injecting a factory instead.',
            addcslashes(implode(' → ', $cycle), "\0..\37\177"),
        ));
    }
}
