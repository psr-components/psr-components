<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Tls13\Alert;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Internal\Tls13\Epoch;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
use PsrComponents\Http\Client\Internal\Tls13\NamedGroup;
use PsrComponents\Http\Client\Internal\Tls13\SignatureScheme;

it('maps each suite to its OpenSSL names', function (CipherSuite $suite, string $hash, int $hashLength, int $keyLength, string $aead, string $headerProtection): void {
    expect($suite->hash())->toBe($hash)
        ->and($suite->hashLength())->toBe($hashLength)
        ->and($suite->keyLength())->toBe($keyLength)
        ->and($suite->aead())->toBe($aead)
        ->and($suite->headerProtection())->toBe($headerProtection);
})->with([
    [CipherSuite::Aes128GcmSha256, 'sha256', 32, 16, 'aes-128-gcm', 'aes-128-ecb'],
    [CipherSuite::Aes256GcmSha384, 'sha384', 48, 32, 'aes-256-gcm', 'aes-256-ecb'],
    [CipherSuite::ChaCha20Poly1305Sha256, 'sha256', 32, 32, 'chacha20-poly1305', 'chacha20'],
]);

it('gives each suite the integrity limit of RFC 9001 section 6.6', function (CipherSuite $suite, int $limit): void {
    expect($suite->integrityLimit())->toBe($limit);
})->with([
    [CipherSuite::Aes128GcmSha256, 2 ** 52],
    [CipherSuite::Aes256GcmSha384, 2 ** 52],
    [CipherSuite::ChaCha20Poly1305Sha256, 2 ** 36],
]);

it('keeps the alert on the failure', function (): void {
    $failure = new HandshakeFailure(Alert::DecodeError, 'x');

    expect($failure->alert)->toBe(Alert::DecodeError)
        ->and($failure->getMessage())->toBe('x');
});

it('uses the registered code points', function (): void {
    expect(CipherSuite::from(0x1303))->toBe(CipherSuite::ChaCha20Poly1305Sha256)
        ->and(NamedGroup::from(0x001d))->toBe(NamedGroup::X25519)
        ->and(NamedGroup::from(0x0017))->toBe(NamedGroup::Secp256r1)
        ->and(array_map(static fn(SignatureScheme $s): int => $s->value, SignatureScheme::cases()))->toBe([0x0403, 0x0503, 0x0804, 0x0805, 0x0806, 0x0807])
        ->and(array_map(static fn(Alert $a): int => $a->value, Alert::cases()))->toBe([10, 40, 42, 43, 45, 46, 47, 48, 50, 51, 70, 80, 109, 110, 120])
        ->and(array_map(static fn(Epoch $epoch): string => $epoch->name, Epoch::cases()))->toBe(['Initial', 'Handshake', 'Application']);
});
