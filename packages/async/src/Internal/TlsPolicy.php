<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Net\Certificate;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Net\TlsServer;

/** @internal */
final class TlsPolicy
{
    public const string SUITES = 'ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305';

    public const string LEGACY = self::SUITES . ':ECDHE-ECDSA-AES128-SHA256:ECDHE-RSA-AES128-SHA256:ECDHE-ECDSA-AES256-SHA384:ECDHE-RSA-AES256-SHA384:ECDHE-ECDSA-AES128-SHA:ECDHE-RSA-AES128-SHA:ECDHE-ECDSA-AES256-SHA:ECDHE-RSA-AES256-SHA:DHE-RSA-AES128-GCM-SHA256:DHE-RSA-AES256-GCM-SHA384:DHE-RSA-CHACHA20-POLY1305:AES128-GCM-SHA256:AES256-GCM-SHA384:AES128-SHA256:AES256-SHA256:AES128-SHA:AES256-SHA';

    public const int CLIENT = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

    public const int SERVER = STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;

    public const array UNCLEARABLE = [
        'local_cert' => "secure it as a client before any connection from its listener is secured as a server, since a server's certificate (local_cert) would otherwise go with it",
        'cafile' => 'state a CA file (caFile) on this TlsClient',
        'capath' => 'state a CA path (caPath) on this TlsClient',
        'alpn_protocols' => 'state the protocols (alpn) on this TlsClient',
    ];

    /** @return array<string, mixed> */
    public static function client(TlsClient $tls, ?string $address): array
    {
        $name = $tls->name;
        $peer = $name ?? $address;

        if ($peer === null && $tls->verify) {
            throw new InvalidOption('name', 'is required to verify a connection that has no IP address: pass the host name its certificate is for, or use TlsClient::insecure() to verify nothing');
        }

        $options = [
            'ciphers' => $tls->legacy ? self::LEGACY : self::SUITES,
            'disable_compression' => true,
            'honor_cipher_order' => false,
            'verify_peer' => $tls->verify,
            'verify_peer_name' => $tls->verify,
            'allow_self_signed' => false,
            'SNI_enabled' => $name !== null,
            'peer_name' => $peer ?? '',
        ];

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

    /** @return array<string, mixed> */
    public static function server(TlsServer $tls, Certificate $certificate): array
    {
        return [
            'ciphers' => self::SUITES,
            'disable_compression' => true,
            'honor_cipher_order' => true,
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => false,
            'SNI_enabled' => false,
            'peer_name' => '',
            'local_cert' => $certificate->chainFile,
            'local_pk' => $certificate->keyFile,
            'alpn_protocols' => implode(',', $tls->alpn),
        ];
    }

    /**
     * @param array<string, mixed> $policy
     * @param list<array-key> $inherited
     */
    public static function refuseInherited(array $policy, array $inherited): void
    {
        foreach (self::UNCLEARABLE as $key => $remedy) {
            if (in_array($key, $inherited, true) && !array_key_exists($key, $policy)) {
                throw new InvalidOption('tls', sprintf('cannot be used here: this stream already carries %1$s, which another connection set and which cannot be cleared, because connections accepted from one listener share their TLS settings; %2$s, or secure this connection on a listener of its own', $key, $remedy));
            }
        }
    }
}
