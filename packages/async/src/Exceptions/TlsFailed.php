<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use RuntimeException;

final class TlsFailed extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly string $peer, public readonly string $reason, public readonly bool $legacy = false)
    {
        parent::__construct(sprintf($legacy
            ? 'The TLS handshake with %s failed (%s). The server ended it with a handshake_failure alert, so it may offer only older TLS 1.2 suites (ECDHE with AES-CBC, DHE, or RSA key exchange), which a TlsClient offers only when made with legacy: true. Upgrade the server if you can, or pass legacy: true to accept those suites. The connection is closed: open a new one to try again.'
            : 'The TLS handshake with %s failed (%s). Check that the certificate is for the name the client expects and signed by a CA it trusts, and that both sides speak TLS 1.2 or 1.3 with an AEAD suite. The connection is closed: open a new one to try again.', $peer === '' ? 'its peer' : $peer, $reason));
    }
}
