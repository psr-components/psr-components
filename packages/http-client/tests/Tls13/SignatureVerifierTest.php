<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Tls13\Alert;
use PsrComponents\Http\Client\Internal\Tls13\Certificate;
use PsrComponents\Http\Client\Internal\Tls13\CertificateVerify;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
use PsrComponents\Http\Client\Internal\Tls13\OpenSslErrors;
use PsrComponents\Http\Client\Internal\Tls13\SignatureScheme;
use PsrComponents\Http\Client\Internal\Tls13\SignatureVerifier;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Tls13\Rfc8448;

/** @return array{OpenSSLAsymmetricKey, string} */
function signingIdentity(SignatureScheme $scheme): array
{
    $options = match ($scheme) {
        SignatureScheme::EcdsaSecp256r1Sha256 => ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'],
        SignatureScheme::EcdsaSecp384r1Sha384 => ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1'],
        SignatureScheme::RsaPssRsaeSha256, SignatureScheme::RsaPssRsaeSha384, SignatureScheme::RsaPssRsaeSha512 => ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048],
        SignatureScheme::Ed25519 => ['private_key_type' => OPENSSL_KEYTYPE_ED25519],
    };

    return selfSignedIdentity($options, SignatureScheme::Ed25519 === $scheme ? 'null' : 'sha256');
}

/**
 * @param array<string, int|string> $options
 *
 * @return array{OpenSSLAsymmetricKey, string}
 */
function selfSignedIdentity(array $options, string $digest = 'sha256'): array
{
    $key = openssl_pkey_new($options);
    $request = $key === false ? false : openssl_csr_new(['commonName' => 'leaf.test'], $key, ['digest_alg' => $digest]);
    $certificate = is_object($request) ? openssl_csr_sign($request, null, $key, 1, ['digest_alg' => $digest]) : false;

    if ($key === false || $certificate === false || !openssl_x509_export($certificate, $pem)) {
        throw new RuntimeException('OpenSSL could not create a test certificate: ' . openssl_error_string());
    }

    OpenSslErrors::drain();

    return [$key, base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s/', '', $pem), true) ?: ''];
}

function serverSignature(SignatureScheme $scheme, OpenSSLAsymmetricKey $key, string $transcriptHash): string
{
    [$algorithm, $padding] = match ($scheme) {
        SignatureScheme::EcdsaSecp256r1Sha256 => [OPENSSL_ALGO_SHA256, 0],
        SignatureScheme::EcdsaSecp384r1Sha384 => [OPENSSL_ALGO_SHA384, 0],
        SignatureScheme::RsaPssRsaeSha256 => [OPENSSL_ALGO_SHA256, OPENSSL_PKCS1_PSS_PADDING],
        SignatureScheme::RsaPssRsaeSha384 => [OPENSSL_ALGO_SHA384, OPENSSL_PKCS1_PSS_PADDING],
        SignatureScheme::RsaPssRsaeSha512 => [OPENSSL_ALGO_SHA512, OPENSSL_PKCS1_PSS_PADDING],
        SignatureScheme::Ed25519 => [0, 0],
    };

    $content = str_repeat("\x20", 64) . 'TLS 1.3, server CertificateVerify' . "\x00" . $transcriptHash;

    if (!openssl_sign($content, $signature, $key, $algorithm, $padding) || !is_string($signature)) {
        throw new RuntimeException('OpenSSL could not sign: ' . openssl_error_string());
    }

    return $signature;
}

function verificationFailure(SignatureScheme $scheme, string $leaf, string $transcriptHash, string $signature): HandshakeFailure
{
    try {
        SignatureVerifier::verify($scheme, $leaf, $transcriptHash, $signature);
    } catch (HandshakeFailure $failure) {
        expect(openssl_error_string())->toBeFalse();

        return $failure;
    }

    throw new RuntimeException('Expected a HandshakeFailure.');
}

/** @return array{string, string} */
function ecdsaIntegers(string $der): array
{
    $rLength = ord($der[3]);

    return [substr($der, 4, $rLength), substr($der, 6 + $rLength, ord($der[5 + $rLength]))];
}

function ecdsaDer(string $r, string $s): string
{
    $body = "\x02" . chr(strlen($r)) . $r . "\x02" . chr(strlen($s)) . $s;

    return "\x30" . chr(strlen($body)) . $body;
}

it('verifies the RFC 8448 server signature', function (): void {
    $transcript = hex2bin(Rfc8448::CLIENT_HELLO . Rfc8448::SERVER_HELLO . Rfc8448::ENCRYPTED_EXTENSIONS . Rfc8448::CERTIFICATE);
    [$leaf] = Certificate::parse(substr(hex2bin(Rfc8448::CERTIFICATE), 4));
    [$scheme, $signature] = CertificateVerify::parse(substr(hex2bin(Rfc8448::CERTIFICATE_VERIFY), 4), [SignatureScheme::RsaPssRsaeSha256]);
    $transcriptHash = hash('sha256', $transcript, true);

    expect(hash('sha256', $transcript . hex2bin(Rfc8448::CERTIFICATE_VERIFY)))->toBe(Rfc8448::CERTIFICATE_VERIFY_HASH)
        ->and(fn() => SignatureVerifier::verify($scheme, $leaf, $transcriptHash, $signature))->not->toThrow(Throwable::class)
        ->and(verificationFailure($scheme, $leaf, hash('sha256', $transcript . "\x00", true), $signature)->alert)->toBe(Alert::DecryptError);
});

it('verifies each scheme', function (SignatureScheme $scheme): void {
    [$key, $leaf] = signingIdentity($scheme);
    $transcriptHash = random_bytes(32);
    $signature = serverSignature($scheme, $key, $transcriptHash);
    $tampered = $signature;
    $tampered[-1] = chr(ord($tampered[-1]) ^ 0x01);

    expect(fn() => SignatureVerifier::verify($scheme, $leaf, $transcriptHash, $signature))->not->toThrow(Throwable::class)
        ->and(openssl_error_string())->toBeFalse()
        ->and(verificationFailure($scheme, $leaf, random_bytes(32), $signature)->alert)->toBe(Alert::DecryptError)
        ->and(verificationFailure($scheme, $leaf, $transcriptHash, $tampered)->alert)->toBe(Alert::DecryptError);
})->with(SignatureScheme::cases());

it('rejects a signature from the wrong key type', function (SignatureScheme $claimed, SignatureScheme $actual): void {
    [$key, $leaf] = signingIdentity($actual);
    $transcriptHash = random_bytes(32);

    expect(verificationFailure($claimed, $leaf, $transcriptHash, serverSignature($actual, $key, $transcriptHash))->alert)->toBe(Alert::IllegalParameter);
})->with([
    'P-384 key under ecdsa_secp256r1_sha256' => [SignatureScheme::EcdsaSecp256r1Sha256, SignatureScheme::EcdsaSecp384r1Sha384],
    'P-256 key under ecdsa_secp384r1_sha384' => [SignatureScheme::EcdsaSecp384r1Sha384, SignatureScheme::EcdsaSecp256r1Sha256],
    'RSA key under ecdsa_secp256r1_sha256' => [SignatureScheme::EcdsaSecp256r1Sha256, SignatureScheme::RsaPssRsaeSha256],
    'Ed25519 key under ecdsa_secp256r1_sha256' => [SignatureScheme::EcdsaSecp256r1Sha256, SignatureScheme::Ed25519],
    'P-256 key under rsa_pss_rsae_sha256' => [SignatureScheme::RsaPssRsaeSha256, SignatureScheme::EcdsaSecp256r1Sha256],
    'Ed25519 key under rsa_pss_rsae_sha512' => [SignatureScheme::RsaPssRsaeSha512, SignatureScheme::Ed25519],
    'RSA key under ed25519' => [SignatureScheme::Ed25519, SignatureScheme::RsaPssRsaeSha256],
    'P-256 key under ed25519' => [SignatureScheme::Ed25519, SignatureScheme::EcdsaSecp256r1Sha256],
]);

it('rejects an RSASSA-PSS key under the rsae schemes', function (SignatureScheme $scheme): void {
    expect(verificationFailure($scheme, Certificates::withRsaPssKey(), random_bytes(32), str_repeat("\x01", 256))->alert)->toBe(Alert::IllegalParameter);
})->with([
    'rsa_pss_rsae_sha256' => [SignatureScheme::RsaPssRsaeSha256],
    'rsa_pss_rsae_sha384' => [SignatureScheme::RsaPssRsaeSha384],
    'rsa_pss_rsae_sha512' => [SignatureScheme::RsaPssRsaeSha512],
]);

it('rejects an ECDSA key on a curve no scheme names', function (): void {
    [$key, $leaf] = selfSignedIdentity(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp521r1']);
    $transcriptHash = random_bytes(48);

    expect(verificationFailure(SignatureScheme::EcdsaSecp384r1Sha384, $leaf, $transcriptHash, serverSignature(SignatureScheme::EcdsaSecp384r1Sha384, $key, $transcriptHash))->alert)
        ->toBe(Alert::IllegalParameter);
});

it('rejects a certificate it cannot read', function (string $leaf): void {
    expect(verificationFailure(SignatureScheme::Ed25519, $leaf, random_bytes(32), str_repeat("\x01", 64))->alert)->toBe(Alert::BadCertificate);
})->with([
    'empty' => [''],
    'not DER' => ['not a certificate'],
    'truncated' => [fn(): string => substr(signingIdentity(SignatureScheme::Ed25519)[1], 0, 40)],
]);

it('rejects non-minimal ECDSA encodings', function (string $mutation): void {
    [$key, $leaf] = signingIdentity(SignatureScheme::EcdsaSecp256r1Sha256);
    $transcriptHash = random_bytes(32);
    $der = serverSignature(SignatureScheme::EcdsaSecp256r1Sha256, $key, $transcriptHash);
    [$r, $s] = ecdsaIntegers($der);

    $mangled = match ($mutation) {
        'extra leading zero on r' => ecdsaDer("\x00" . $r, $s),
        'long-form length' => "\x30\x81" . substr($der, 1),
        'trailing bytes' => $der . "\x00",
        'extra leading zero on s' => ecdsaDer($r, "\x00" . $s),
        'negative r' => ecdsaDer("\x80" . ltrim($r, "\x00"), $s),
        'empty r' => ecdsaDer('', $s),
        'missing s' => "\x30" . chr(2 + strlen($r)) . "\x02" . chr(strlen($r)) . $r,
        'r overruns the sequence' => "\x30" . chr(strlen($der) - 2) . "\x02\x7f" . substr($der, 4),
        'wrong outer tag' => "\x31" . substr($der, 1),
        'wrong integer tag' => substr($der, 0, 2) . "\x03" . substr($der, 3),
        'outer length too short' => "\x30" . chr(ord($der[1]) - 1) . substr($der, 2),
        'one byte' => "\x30",
        'empty' => '',
    };

    $failure = verificationFailure(SignatureScheme::EcdsaSecp256r1Sha256, $leaf, $transcriptHash, $mangled);

    expect(fn() => SignatureVerifier::verify(SignatureScheme::EcdsaSecp256r1Sha256, $leaf, $transcriptHash, $der))->not->toThrow(Throwable::class)
        ->and($failure->alert)->toBe(Alert::DecryptError)
        ->and($failure->getMessage())->toContain('not minimal DER');
})->with([
    'extra leading zero on r',
    'long-form length',
    'trailing bytes',
    'extra leading zero on s',
    'negative r',
    'empty r',
    'missing s',
    'r overruns the sequence',
    'wrong outer tag',
    'wrong integer tag',
    'outer length too short',
    'one byte',
    'empty',
]);

it('accepts integers with the high bit set', function (SignatureScheme $scheme, int $width): void {
    [$key, $leaf] = signingIdentity($scheme);

    for ($attempt = 0; $attempt < 500; ++$attempt) {
        $transcriptHash = random_bytes(32);
        $der = serverSignature($scheme, $key, $transcriptHash);
        [$r, $s] = ecdsaIntegers($der);

        if (strlen($r) === $width + 1 && strlen($s) === $width + 1) {
            break;
        }
    }

    expect(strlen($r))->toBe($width + 1)
        ->and(ord($r[0]))->toBe(0)
        ->and(ord($r[1]))->toBeGreaterThanOrEqual(0x80)
        ->and(strlen($s))->toBe($width + 1)
        ->and(ord($s[0]))->toBe(0)
        ->and(ord($s[1]))->toBeGreaterThanOrEqual(0x80)
        ->and(fn() => SignatureVerifier::verify($scheme, $leaf, $transcriptHash, $der))->not->toThrow(Throwable::class);
})->with([
    'P-256' => [SignatureScheme::EcdsaSecp256r1Sha256, 32],
    'P-384' => [SignatureScheme::EcdsaSecp384r1Sha384, 48],
]);
