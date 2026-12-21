<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

use OpenSSLAsymmetricKey;

/**
 * @internal
 */
final class SignatureVerifier
{
    private const string CONTEXT = "TLS 1.3, server CertificateVerify\x00";

    public static function verify(SignatureScheme $scheme, string $leafDer, string $transcriptHash, string $signature): void
    {
        [$type, $curve, $algorithm, $padding] = match ($scheme) {
            SignatureScheme::EcdsaSecp256r1Sha256 => [OPENSSL_KEYTYPE_EC, 'prime256v1', OPENSSL_ALGO_SHA256, 0],
            SignatureScheme::EcdsaSecp384r1Sha384 => [OPENSSL_KEYTYPE_EC, 'secp384r1', OPENSSL_ALGO_SHA384, 0],
            SignatureScheme::RsaPssRsaeSha256 => [OPENSSL_KEYTYPE_RSA, null, OPENSSL_ALGO_SHA256, OPENSSL_PKCS1_PSS_PADDING],
            SignatureScheme::RsaPssRsaeSha384 => [OPENSSL_KEYTYPE_RSA, null, OPENSSL_ALGO_SHA384, OPENSSL_PKCS1_PSS_PADDING],
            SignatureScheme::RsaPssRsaeSha512 => [OPENSSL_KEYTYPE_RSA, null, OPENSSL_ALGO_SHA512, OPENSSL_PKCS1_PSS_PADDING],
            SignatureScheme::Ed25519 => [OPENSSL_KEYTYPE_ED25519, null, 0, 0],
        };

        $key = self::publicKey($leafDer);

        if (!self::keyMatches($key, $type, $curve)) {
            throw new HandshakeFailure(Alert::IllegalParameter, sprintf('the server signed with %s, which the key in its certificate cannot produce', $scheme->name));
        }

        if ($curve !== null && !self::isMinimalDer($signature)) {
            throw new HandshakeFailure(Alert::DecryptError, 'the server sent an ECDSA signature that is not minimal DER');
        }

        $verified = openssl_verify(str_repeat("\x20", 64) . self::CONTEXT . $transcriptHash, $signature, $key, $algorithm, $padding);
        self::drainErrors();

        if ($verified !== 1) {
            throw new HandshakeFailure(Alert::DecryptError, 'the server CertificateVerify signature does not verify against the key in its certificate');
        }
    }

    private static function publicKey(string $leafDer): OpenSSLAsymmetricKey
    {
        $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($leafDer), 64, "\n") . "-----END CERTIFICATE-----\n";
        $key = openssl_pkey_get_public($pem);
        self::drainErrors();

        if ($key === false) {
            throw new HandshakeFailure(Alert::BadCertificate, 'the server certificate is not an X.509 certificate with a public key OpenSSL can read');
        }

        return $key;
    }

    private static function keyMatches(OpenSSLAsymmetricKey $key, int $type, ?string $curve): bool
    {
        $details = openssl_pkey_get_details($key);
        self::drainErrors();

        if ($details === false || $details['type'] !== $type) {
            return false;
        }

        return (isset($details['ec']) && \is_array($details['ec']) ? $details['ec']['curve_name'] ?? null : null) === $curve;
    }

    private static function isMinimalDer(string $signature): bool
    {
        $length = \strlen($signature);

        if ($length < 2 || $signature[0] !== "\x30" || \ord($signature[1]) !== $length - 2 || $length - 2 >= 0x80) {
            return false;
        }

        $sOffset = self::integerEnd($signature, 2);

        return $sOffset !== null && self::integerEnd($signature, $sOffset) === $length;
    }

    private static function integerEnd(string $der, int $offset): ?int
    {
        $header = substr($der, $offset, 4);

        if (\strlen($header) < 3 || $header[0] !== "\x02") {
            return null;
        }

        $size = \ord($header[1]);
        $first = \ord($header[2]);
        $end = $offset + 2 + $size;
        $minimal = $size >= 1 && $end <= \strlen($der) && $first < 0x80 && ($first !== 0 || ($size > 1 && \ord($header[3]) >= 0x80));

        return $minimal ? $end : null;
    }

    private static function drainErrors(): void
    {
        while (openssl_error_string() !== false) {
        }
    }
}
