<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use RuntimeException;

final class TlsFailed extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly string $peer, string $reason)
    {
        parent::__construct(sprintf('The TLS handshake with %s failed (%s). Check that the peer serves a certificate for the name you expect, signed by a CA you trust, over TLS 1.2 or 1.3 with an AEAD suite. The connection is closed: open a new one to try again.', $peer === '' ? 'its peer' : $peer, $reason));
    }
}
