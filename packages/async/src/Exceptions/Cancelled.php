<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use Error;

final class Cancelled extends Error
{
    /** @internal */
    public function __construct()
    {
        parent::__construct('This task was cancelled. Let Cancelled propagate; do not catch it. Clean-up that has to wait belongs in Scope::shield().');
    }
}
