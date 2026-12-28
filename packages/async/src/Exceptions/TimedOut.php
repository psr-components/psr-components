<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use RuntimeException;

final class TimedOut extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly float $seconds, public readonly string $operation = 'scope')
    {
        parent::__construct($operation === 'scope'
            ? sprintf('The scope timed out after %s seconds. Raise its timeout, or make the work inside it finish sooner.', $seconds)
            : sprintf('The %s timed out after %s seconds. Raise its timeout, or find out why the peer is slow to answer.', $operation, $seconds));
    }
}
