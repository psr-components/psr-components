<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Fuzz;

use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
use PsrComponents\Http\Client\Internal\Tls13\KeyShare;
use PsrComponents\Http\Client\Internal\Tls13\NamedGroup;
use PsrComponents\Http\Client\Tls;

final class Tls13Client
{
    public const array CIPHERS = ['aes-128-gcm', 'aes-128-ecb', 'aes-256-gcm', 'aes-256-ecb', 'chacha20-poly1305', 'chacha20'];

    public static function create(KeyShare $secp256r1): ClientHandshake
    {
        return new ClientHandshake(
            'localhost',
            ['h3'],
            'client transport parameters',
            new CertificateValidator(Tls::insecure()),
            new Capabilities(self::CIPHERS, true, true, true, true),
            static fn(NamedGroup $group): KeyShare => $group === NamedGroup::X25519 ? KeyShare::fromPrivate($group, str_repeat("\x07", 32)) : $secp256r1,
            static fn(int $length): string => str_repeat("\x42", $length),
        );
    }
}
