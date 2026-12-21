<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Exceptions;

use InvalidArgumentException;

final class InvalidOption extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly string $option, public readonly string $reason)
    {
        parent::__construct(sprintf('The %s option %s.', $option, addcslashes(preg_replace('/\.$/D', '', $reason) ?? $reason, "\0..\37\177")));
    }
}
