<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Internal\Tls13\Hkdf;

/**
 * @internal
 */
final class InitialSecrets
{
    private const string SALT = '38762cf7f55934b34d179ae6a4c80cadccbb7f0a';

    /** @return array{Keys, Keys} */
    public static function for(string $destinationConnectionId): array
    {
        $suite = CipherSuite::Aes128GcmSha256;
        $initial = Hkdf::extract($suite->hash(), (string) hex2bin(self::SALT), $destinationConnectionId);

        return [
            Keys::derive($suite, Hkdf::expandLabel($suite->hash(), $initial, 'client in', '', 32)),
            Keys::derive($suite, Hkdf::expandLabel($suite->hash(), $initial, 'server in', '', 32)),
        ];
    }
}
