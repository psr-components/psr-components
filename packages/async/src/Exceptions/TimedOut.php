<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use RuntimeException;

final class TimedOut extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly float $seconds)
    {
        parent::__construct(sprintf('The scope timed out after %s seconds. Raise its timeout, or make the work inside it finish sooner.', $seconds));
    }
}
