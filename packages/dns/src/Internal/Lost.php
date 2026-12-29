<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use RuntimeException;

/** @internal */
final class Lost extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The connection to the name server ended before its reply.');
    }
}
