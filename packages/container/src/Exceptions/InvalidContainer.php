<?php

declare(strict_types=1);

namespace PsrComponents\Container\Exceptions;

use LogicException;
use Psr\Container\ContainerExceptionInterface;

final class InvalidContainer extends LogicException implements ContainerExceptionInterface
{
    /**
     * @internal
     * @param non-empty-list<ContainerExceptionInterface> $problems
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(sprintf(
            "The container has %d problem%s:\n%s\nFix each one, then check again.",
            \count($problems),
            \count($problems) === 1 ? '' : 's',
            implode("\n", array_map(static fn(ContainerExceptionInterface $problem): string => '- ' . $problem->getMessage(), $problems)),
        ));
    }
}
