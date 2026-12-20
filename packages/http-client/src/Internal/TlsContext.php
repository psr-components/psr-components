<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use PsrComponents\Http\Client\Tls;

/**
 * @internal
 */
final class TlsContext
{
    /**
     * @param list<string> $alpn
     * @return array<string, bool|int|string>
     */
    public static function options(Tls $tls, string $peerName, array $alpn = ['http/1.1']): array
    {
        $options = [
            'verify_peer' => $tls->verify,
            'verify_peer_name' => $tls->verify,
            'peer_name' => $peerName,
            'SNI_enabled' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            'alpn_protocols' => implode(',', $alpn),
        ];

        if (!$tls->verify) {
            $options['allow_self_signed'] = true;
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
