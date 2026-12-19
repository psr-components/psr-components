<?php

declare(strict_types=1);

namespace PsrComponents\Container\Exceptions;

use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;

final class NotFound extends RuntimeException implements NotFoundExceptionInterface
{
    public function __construct(public readonly string $id, public readonly string $reason)
    {
        parent::__construct(sprintf(
            'No service "%s": it %s. Add a definition for it, such as %s::class => SomeImplementation::class, or ask for a concrete class.',
            addcslashes($id, "\0..\37\177"),
            $reason,
            addcslashes($id, "\0..\37\177"),
        ));
    }
}
