<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Exceptions;

use PsrComponents\Dns\ResolverExceptionInterface;
use RuntimeException;

final class SystemUnsupported extends RuntimeException implements ResolverExceptionInterface
{
    public function __construct(public readonly string $system)
    {
        parent::__construct(sprintf('The package cannot read the resolver configuration of %s. Pass servers to new Resolver() instead of calling Resolver::system().', $system));
    }
}
