<?php

declare(strict_types=1);

namespace PsrComponents\Container\Exceptions;

use LogicException;
use Psr\Container\ContainerExceptionInterface;

final class ScopeViolation extends LogicException implements ContainerExceptionInterface
{
    /**
     * @internal
     * @param list<string> $path
     */
    public function __construct(public readonly ?string $shared, public readonly string $scoped, public readonly array $path)
    {
        parent::__construct(addcslashes($shared === null
            ? sprintf('Scoped service "%s" was requested from the root container. Call $container->scope() once per request or job, and resolve it from that scope.', $scoped)
            : sprintf('Shared service "%s" depends on scoped service "%s" (%s). A shared service lives as long as the process, so it would keep the first request\'s %s. Mark %s as scoped too, or pass %s to its methods per request.', $shared, $scoped, implode(' → ', $path), $scoped, $shared, $scoped), "\0..\37\177"));
    }
}
