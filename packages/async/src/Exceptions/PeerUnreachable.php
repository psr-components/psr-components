<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use RuntimeException;

final class PeerUnreachable extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly string $address, public readonly int $port, public readonly string $reason)
    {
        parent::__construct(sprintf('The system or the network reported that %s port %d cannot be reached (%s). The socket is still usable: send again, or try another address.', $address, $port, $reason));
    }
}
