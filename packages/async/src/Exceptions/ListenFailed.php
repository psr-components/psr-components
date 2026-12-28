<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use RuntimeException;

final class ListenFailed extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly string $address, string $reason, bool $accepting = false)
    {
        parent::__construct($accepting
            ? sprintf('Accepting a connection on %s failed because the process is out of file descriptors or memory (%s). Close connections you no longer need or raise the limit on open files, and wait a moment before accepting again.', $address, $reason)
            : sprintf('Cannot listen on %s (%s). Choose another address or port, or stop whatever holds this one.', $address, $reason));
    }
}
