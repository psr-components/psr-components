<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
enum NamedGroup: int
{
    case X25519 = 0x001d;
    case Secp256r1 = 0x0017;
}
