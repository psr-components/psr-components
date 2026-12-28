<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use RuntimeException;

final class ConnectionLost extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly string $remote, public readonly bool $cut = false, string $detail = '')
    {
        $peer = $remote === '' ? 'its peer' : $remote;

        parent::__construct($cut
            ? sprintf('A write to %s was cut short by a timeout or a cancellation, so the peer may hold half a message and this connection can no longer write. Read what is left if you need it, then close the connection and open a new one.', $peer)
            : sprintf('The connection to %s was lost: the peer reset it or went away%s. Close the connection and open a new one.', $peer, $detail === '' ? '' : " ({$detail})"));
    }
}
