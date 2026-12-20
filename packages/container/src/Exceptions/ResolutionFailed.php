<?php

declare(strict_types=1);

namespace PsrComponents\Container\Exceptions;

use Psr\Container\ContainerExceptionInterface;
use RuntimeException;
use Throwable;

final class ResolutionFailed extends RuntimeException implements ContainerExceptionInterface
{
    /**
     * @internal
     * @param list<string> $path
     */
    public function __construct(
        public readonly string $id,
        public readonly array $path,
        public readonly string $reason,
        ?Throwable $previous = null,
    ) {
        parent::__construct(sprintf(
            'Could not resolve "%s" (%s): %s',
            addcslashes($id, "\0..\37\177"),
            addcslashes(implode(' → ', $path), "\0..\37\177"),
            addcslashes($reason, "\0..\37\177"),
        ), 0, $previous);
    }
}
