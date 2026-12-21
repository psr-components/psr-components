<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Tls13\Alert;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
use PsrComponents\Http\Client\Internal\Tls13\KeyShare;
use PsrComponents\Http\Client\Internal\Tls13\NamedGroup;
use PsrComponents\Http\Client\Tests\Tls13\Rfc8448;

it('matches RFC 7748 X25519', function (): void {
    $alice = KeyShare::fromPrivate(NamedGroup::X25519, hex2bin('77076d0a7318a57d3c16c17251b26645df4c2f87ebc0992ab177fba51db92c2a'));
    $bob = KeyShare::fromPrivate(NamedGroup::X25519, hex2bin('5dab087e624a8a4b79e17f8b83800ee66f3bb1292618b6fd1c2f8b27ff88e0eb'));

    expect(bin2hex($alice->public))->toBe('8520f0098930a754748b7ddcb43ef75a0dbf3a0d26381af4eba4a98eaa9b4e6a')
        ->and(bin2hex($bob->public))->toBe('de9edb7d7b7dc1b4d35b61c2ece435373f8343c85b78674dadfc7e146f882b4f')
        ->and(bin2hex($alice->agree($bob->public)))->toBe('4a5d9d5ba4ce2de1728e3bf480350f25e07e21c947d19e3376f09b3c1e161742')
        ->and(bin2hex($bob->agree($alice->public)))->toBe('4a5d9d5ba4ce2de1728e3bf480350f25e07e21c947d19e3376f09b3c1e161742');
});

it('reproduces the RFC 8448 shared secret', function (): void {
    $client = KeyShare::fromPrivate(NamedGroup::X25519, hex2bin(Rfc8448::CLIENT_PRIVATE));

    expect(bin2hex($client->public))->toBe(Rfc8448::CLIENT_SHARE)
        ->and(bin2hex($client->agree(hex2bin(Rfc8448::SERVER_SHARE))))->toBe(Rfc8448::SHARED_SECRET);
});

it('generates fresh X25519 shares', function (): void {
    $one = KeyShare::generate(NamedGroup::X25519);
    $two = KeyShare::generate(NamedGroup::X25519);

    expect($one->group)->toBe(NamedGroup::X25519)
        ->and(strlen($one->public))->toBe(32)
        ->and($one->public)->not->toBe($two->public)
        ->and($one->agree($two->public))->toBe($two->agree($one->public));
});

it('leaves the OpenSSL error queue empty after generating a share', function (NamedGroup $group): void {
    openssl_pkey_get_public('not a key');
    KeyShare::generate($group);

    expect(openssl_error_string())->toBeFalse();
})->with(NamedGroup::cases());

it('agrees with itself on secp256r1', function (): void {
    $one = KeyShare::generate(NamedGroup::Secp256r1);
    $two = KeyShare::generate(NamedGroup::Secp256r1);

    expect($one->group)->toBe(NamedGroup::Secp256r1)
        ->and(strlen($one->public))->toBe(65)
        ->and($one->public[0])->toBe("\x04")
        ->and(strlen($one->agree($two->public)))->toBe(32)
        ->and($one->agree($two->public))->toBe($two->agree($one->public));
});

it('rejects fromPrivate outside X25519', function (): void {
    KeyShare::fromPrivate(NamedGroup::Secp256r1, str_repeat("\x01", 32));
})->throws(LogicException::class);

it('rejects a private key of the wrong length', function (): void {
    KeyShare::fromPrivate(NamedGroup::X25519, 'short');
})->throws(LogicException::class);

it('rejects malformed peer shares', function (NamedGroup $group, string $peer): void {
    $share = KeyShare::generate($group);

    try {
        $share->agree($peer);
        $this->fail('Expected HandshakeFailure.');
    } catch (HandshakeFailure $failure) {
        expect($failure->alert)->toBe(Alert::IllegalParameter)
            ->and(openssl_error_string())->toBeFalse();
    }
})->with([
    'x25519 too short' => [NamedGroup::X25519, str_repeat("\x09", 31)],
    'x25519 too long' => [NamedGroup::X25519, str_repeat("\x09", 33)],
    'x25519 empty' => [NamedGroup::X25519, ''],
    'x25519 zero point' => [NamedGroup::X25519, str_repeat("\0", 32)],
    'x25519 low order point 1' => [NamedGroup::X25519, "\x01" . str_repeat("\0", 31)],
    'x25519 low order point 325606' => [NamedGroup::X25519, hex2bin('e0eb7a7c3b41b8ae1656e3faf19fc46ada098deb9c32b1fd866205165f49b800')],
    'p256 too short' => [NamedGroup::Secp256r1, "\x04" . str_repeat("\x01", 63)],
    'p256 too long' => [NamedGroup::Secp256r1, "\x04" . str_repeat("\x01", 65)],
    'p256 compressed' => [NamedGroup::Secp256r1, "\x02" . str_repeat("\x01", 32)],
    'p256 wrong prefix' => [NamedGroup::Secp256r1, "\x05" . str_repeat("\x01", 64)],
    'p256 off curve' => [NamedGroup::Secp256r1, "\x04" . str_repeat("\x01", 64)],
    'p256 infinity' => [NamedGroup::Secp256r1, "\x04" . str_repeat("\0", 64)],
]);
