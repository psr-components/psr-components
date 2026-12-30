<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use RuntimeException;

final class TlsFailed extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly string $peer, public readonly string $reason)
    {
        parent::__construct(sprintf('The TLS handshake with %s failed (%s). Check that the certificate is for the name the client expects and signed by a CA it trusts, and that both sides speak TLS 1.2 or 1.3 with an AEAD suite. The connection is closed: open a new one to try again.', $peer === '' ? 'its peer' : $peer, $reason));
    }
}
