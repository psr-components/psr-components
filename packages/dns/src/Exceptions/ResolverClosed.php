<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Exceptions;

use PsrComponents\Dns\ResolverExceptionInterface;
use RuntimeException;

final class ResolverClosed extends RuntimeException implements ResolverExceptionInterface
{
    public function __construct()
    {
        parent::__construct('The resolver is closed. Make a new resolver to look anything up.');
    }
}
