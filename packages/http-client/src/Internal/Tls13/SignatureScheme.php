<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
enum SignatureScheme: int
{
    case EcdsaSecp256r1Sha256 = 0x0403;
    case EcdsaSecp384r1Sha384 = 0x0503;
    case RsaPssRsaeSha256 = 0x0804;
    case RsaPssRsaeSha384 = 0x0805;
    case RsaPssRsaeSha512 = 0x0806;
    case Ed25519 = 0x0807;
}
