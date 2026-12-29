<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use RuntimeException;

/** @internal */
final class Unusable extends RuntimeException
{
    public function __construct(public readonly string $service, public readonly string $reason, public readonly bool $method = false)
    {
        parent::__construct(\sprintf('%s cannot be used: %s.', $service, rtrim($reason, '.')));
    }
}
