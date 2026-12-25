<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use LogicException;

final class ScopeClosed extends LogicException
{
    /** @internal */
    public function __construct()
    {
        parent::__construct('This scope has already returned. Spawn tasks before Scope::open() returns.');
    }
}
