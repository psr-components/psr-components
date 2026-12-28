<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Net\TlsClient;

/** @internal */
final class TlsPolicy
{
    public const string SUITES = 'ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305';

    public const int CLIENT = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

    /** @return array<string, mixed> */
    public static function client(TlsClient $tls, ?string $address): array
    {
        $name = $tls->name;
        $peer = $name ?? $address;

        if ($peer === null && $tls->verify) {
            throw new InvalidOption('name', 'is required to verify a connection that has no IP address: pass the host name its certificate is for, or use TlsClient::insecure() to verify nothing');
        }

        $options = [
            'ciphers' => self::SUITES,
            'disable_compression' => true,
            'verify_peer' => $tls->verify,
            'verify_peer_name' => $tls->verify,
            'allow_self_signed' => false,
            'SNI_enabled' => $name !== null,
        ];

        if ($peer !== null) {
            $options['peer_name'] = $peer;
        }

        if ($tls->alpn !== []) {
            $options['alpn_protocols'] = implode(',', $tls->alpn);
        }

        if ($tls->caFile !== null) {
            $options['cafile'] = $tls->caFile;
        }

        if ($tls->caPath !== null) {
            $options['capath'] = $tls->caPath;
        }

        return $options;
    }
}
