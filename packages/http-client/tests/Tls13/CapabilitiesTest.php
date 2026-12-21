<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Internal\Tls13\NamedGroup;
use PsrComponents\Http\Client\Internal\Tls13\SignatureScheme;

it('detects everything on this PHP', function (): void {
    $capabilities = Capabilities::detect();

    expect($capabilities->missing())->toBe([])
        ->and($capabilities->suites())->toBe([
            CipherSuite::Aes128GcmSha256,
            CipherSuite::Aes256GcmSha384,
            CipherSuite::ChaCha20Poly1305Sha256,
        ])
        ->and($capabilities->groups())->toBe([NamedGroup::X25519, NamedGroup::Secp256r1])
        ->and($capabilities->schemes())->toBe(SignatureScheme::cases())
        ->and(Capabilities::detect())->toBe($capabilities);
});

it('leaves the OpenSSL error queue empty after detecting', function (): void {
    $detected = new ReflectionProperty(Capabilities::class, 'detected');
    $previous = $detected->getValue();
    $detected->setValue(null, null);
    openssl_pkey_get_public('not a key');

    try {
        Capabilities::detect();
    } finally {
        $detected->setValue(null, $previous);
    }

    expect(openssl_error_string())->toBeFalse();
});

it('drops ChaCha20 when OpenSSL lacks it', function (): void {
    $capabilities = new Capabilities(['aes-128-gcm', 'aes-128-ecb', 'aes-256-gcm', 'aes-256-ecb'], true, true, true, true);

    expect($capabilities->suites())->toBe([CipherSuite::Aes128GcmSha256, CipherSuite::Aes256GcmSha384]);
});

it('drops a suite whose header protection cipher is missing', function (): void {
    $capabilities = new Capabilities(['aes-128-gcm', 'aes-128-ecb', 'aes-256-gcm', 'chacha20-poly1305'], true, true, true, true);

    expect($capabilities->suites())->toBe([CipherSuite::Aes128GcmSha256]);
});

it('names what is missing', function (): void {
    $capabilities = new Capabilities([], false, false, false, false);

    expect($capabilities->missing())->toBe([
        'aes-128-gcm',
        'aes-128-ecb',
        'X25519 or secp256r1 key exchange',
        'RSA-PSS signature verification',
    ]);
});

it('names only the missing ciphers and accepts one key exchange', function (): void {
    $capabilities = new Capabilities(['aes-128-gcm'], false, true, true, false);

    expect($capabilities->missing())->toBe(['aes-128-ecb'])
        ->and($capabilities->groups())->toBe([NamedGroup::Secp256r1]);
});

it('offers only the schemes it can verify', function (): void {
    $capabilities = new Capabilities([], true, true, false, false);

    expect($capabilities->schemes())->toBe([
        SignatureScheme::EcdsaSecp256r1Sha256,
        SignatureScheme::EcdsaSecp384r1Sha384,
    ]);
});

it('offers ed25519 and PSS independently', function (): void {
    expect(new Capabilities([], true, true, true, false)->schemes())->not->toContain(SignatureScheme::Ed25519)
        ->and(new Capabilities([], true, true, false, true)->schemes())->toBe([
            SignatureScheme::EcdsaSecp256r1Sha256,
            SignatureScheme::EcdsaSecp384r1Sha384,
            SignatureScheme::Ed25519,
        ]);
});
