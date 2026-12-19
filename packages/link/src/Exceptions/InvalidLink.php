<?php

declare(strict_types=1);

namespace PsrComponents\Link\Exceptions;

use InvalidArgumentException;

final class InvalidLink extends InvalidArgumentException
{
    public function __construct(public readonly string $reason, public readonly ?string $attribute = null)
    {
        parent::__construct($reason);
    }
}
