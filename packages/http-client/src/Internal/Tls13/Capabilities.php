<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
final class Capabilities
{
    private static ?self $detected = null;

    /**
     * @param list<string> $ciphers lowercase OpenSSL cipher names
     */
    public function __construct(
        private readonly array $ciphers,
        private readonly bool $x25519,
        private readonly bool $secp256r1,
        private readonly bool $pss,
        private readonly bool $ed25519,
    ) {}

    public static function detect(): self
    {
        return self::$detected ??= self::probe();
    }

    /**
     * @return list<CipherSuite>
     */
    public function suites(): array
    {
        return array_values(array_filter(
            CipherSuite::cases(),
            fn(CipherSuite $suite): bool => $this->has($suite->aead()) && $this->has($suite->headerProtection()),
        ));
    }

    /**
     * @return list<NamedGroup>
     */
    public function groups(): array
    {
        return array_values(array_filter(
            NamedGroup::cases(),
            fn(NamedGroup $group): bool => match ($group) {
                NamedGroup::X25519 => $this->x25519,
                NamedGroup::Secp256r1 => $this->secp256r1,
            },
        ));
    }

    /**
     * @return list<SignatureScheme>
     */
    public function schemes(): array
    {
        return array_values(array_filter(
            SignatureScheme::cases(),
            fn(SignatureScheme $scheme): bool => match ($scheme) {
                SignatureScheme::EcdsaSecp256r1Sha256, SignatureScheme::EcdsaSecp384r1Sha384 => true,
                SignatureScheme::RsaPssRsaeSha256, SignatureScheme::RsaPssRsaeSha384, SignatureScheme::RsaPssRsaeSha512 => $this->pss,
                SignatureScheme::Ed25519 => $this->ed25519,
            },
        ));
    }

    /**
     * @return list<string>
     */
    public function missing(): array
    {
        $missing = array_values(array_filter(
            ['aes-128-gcm', 'aes-128-ecb'],
            fn(string $cipher): bool => !$this->has($cipher),
        ));

        if (!$this->x25519 && !$this->secp256r1) {
            $missing[] = 'X25519 or secp256r1 key exchange';
        }

        if (!$this->pss) {
            $missing[] = 'RSA-PSS signature verification';
        }

        return $missing;
    }

    private function has(string $cipher): bool
    {
        return \in_array($cipher, $this->ciphers, true);
    }

    private static function probe(): self
    {
        /** @var list<string> $methods */
        $methods = openssl_get_cipher_methods();
        $ciphers = array_map(strtolower(...), $methods);
        $capabilities = new self(
            $ciphers,
            self::canGenerate(['private_key_type' => OPENSSL_KEYTYPE_X25519]),
            self::canGenerate(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']),
            \defined('OPENSSL_PKCS1_PSS_PADDING'),
            self::canGenerate(['private_key_type' => OPENSSL_KEYTYPE_ED25519]),
        );
        OpenSslErrors::drain();

        return $capabilities;
    }

    /**
     * @param array<string, int|string> $options
     */
    private static function canGenerate(array $options): bool
    {
        return false !== @openssl_pkey_new($options);
    }
}
