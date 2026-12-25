<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use RuntimeException;

final class Deadlock extends RuntimeException
{
    /**
     * @internal
     *
     * @param list<string> $waiting
     */
    public function __construct(public readonly array $waiting)
    {
        parent::__construct(sprintf(
            'Every task is waiting and nothing can wake any of them. Make one of them wake the others, or give the wait a timeout. Waiting at: %s.',
            implode(', ', $waiting),
        ));
    }
}
