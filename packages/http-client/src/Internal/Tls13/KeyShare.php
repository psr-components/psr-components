<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

use LogicException;
use OpenSSLAsymmetricKey;

/**
 * @internal
 */
final readonly class KeyShare
{
    private function __construct(
        public NamedGroup $group,
        public string $public,
        private OpenSSLAsymmetricKey $key,
    ) {}

    public static function generate(NamedGroup $group): self
    {
        $key = openssl_pkey_new(match ($group) {
            NamedGroup::X25519 => ['private_key_type' => OPENSSL_KEYTYPE_X25519],
            NamedGroup::Secp256r1 => ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'],
        });

        if (false === $key) {
            throw new LogicException('OpenSSL cannot generate a ' . $group->name . ' key.');
        }

        return self::wrap($group, $key);
    }

    public static function fromPrivate(NamedGroup $group, string $private): self
    {
        if (NamedGroup::X25519 !== $group || 32 !== \strlen($private)) {
            throw new LogicException('fromPrivate() takes 32 raw bytes for X25519 only.');
        }

        $key = openssl_pkey_new(['x25519' => ['priv_key' => $private]]);

        if (false === $key) {
            throw new LogicException('OpenSSL cannot import the X25519 private key.');
        }

        return self::wrap($group, $key);
    }

    public function agree(string $peerPublic): string
    {
        $peer = $this->importPeer($peerPublic);
        $secret = openssl_pkey_derive($peer, $this->key);
        self::drainErrors();

        if (false === $secret) {
            throw new HandshakeFailure(Alert::IllegalParameter, 'The peer key share could not be used for key agreement.');
        }

        if (NamedGroup::X25519 === $this->group && hash_equals(str_repeat("\0", 32), $secret)) {
            throw new HandshakeFailure(Alert::IllegalParameter, 'The peer X25519 key share is a low-order point.');
        }

        return $secret;
    }

    private static function wrap(NamedGroup $group, OpenSSLAsymmetricKey $key): self
    {
        $details = openssl_pkey_get_details($key);

        if (false === $details) {
            throw new LogicException('OpenSSL cannot describe the generated key.');
        }

        if (NamedGroup::X25519 === $group) {
            /** @var array{x25519: array{pub_key: string}} $details */
            return new self($group, $details['x25519']['pub_key'], $key);
        }

        /** @var array{ec: array{x: string, y: string}} $details */
        $public = "\x04"
            . str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)
            . str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

        return new self($group, $public, $key);
    }

    private function importPeer(string $peerPublic): OpenSSLAsymmetricKey
    {
        $options = match ($this->group) {
            NamedGroup::X25519 => 32 === \strlen($peerPublic) ? ['x25519' => ['pub_key' => $peerPublic]] : null,
            NamedGroup::Secp256r1 => 65 === \strlen($peerPublic) && "\x04" === $peerPublic[0]
                ? ['ec' => ['curve_name' => 'prime256v1', 'x' => substr($peerPublic, 1, 32), 'y' => substr($peerPublic, 33, 32)]]
                : null,
        };

        $peer = null === $options ? false : @openssl_pkey_new($options);
        self::drainErrors();

        if (false === $peer) {
            throw new HandshakeFailure(Alert::IllegalParameter, 'The peer key share is not a valid ' . $this->group->name . ' public value.');
        }

        return $peer;
    }

    private static function drainErrors(): void
    {
        while (false !== openssl_error_string()) {
        }
    }
}
