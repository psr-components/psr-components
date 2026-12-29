<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use RuntimeException;

/** @internal */
final class Malformed extends RuntimeException
{
    public function __construct(public readonly string $what)
    {
        parent::__construct(sprintf('The DNS message is malformed: %s.', $what));
    }
}
