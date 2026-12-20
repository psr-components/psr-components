<?php

declare(strict_types=1);

namespace PsrComponents\Container\Exceptions;

use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;

final class NotFound extends RuntimeException implements NotFoundExceptionInterface
{
    /** @internal */
    public function __construct(public readonly string $id, public readonly string $reason)
    {
        parent::__construct(sprintf('No service "%s": it %s.', addcslashes($id, "\0..\37\177"), addcslashes($reason, "\0..\37\177")));
    }
}
