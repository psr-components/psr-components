<?php

declare(strict_types=1);

namespace PsrComponents\Link\Exceptions;

use InvalidArgumentException;

final class InvalidLink extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly ?string $attribute, public readonly string $reason)
    {
        parent::__construct(addcslashes($reason, "\0..\37\177"));
    }
}
