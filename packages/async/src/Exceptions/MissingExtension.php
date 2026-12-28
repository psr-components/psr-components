<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use RuntimeException;

final class MissingExtension extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly string $extension)
    {
        parent::__construct(sprintf('This needs ext-%1$s, which this PHP does not load. Install ext-%1$s and enable it in php.ini, then run again.', $extension));
    }
}
