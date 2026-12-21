<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use LogicException;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Internal\Tls13\Hkdf;
use PsrComponents\Http\Client\Internal\Tls13\OpenSslErrors;

/**
 * @internal
 */
final readonly class Keys
{
    private const int TAG_LENGTH = 16;

    private function __construct(
        public CipherSuite $suite,
        public string $secret,
        public string $key,
        public string $iv,
        public string $hp,
    ) {}

    public static function derive(CipherSuite $suite, string $secret): self
    {
        $hash = $suite->hash();

        return new self(
            $suite,
            $secret,
            Hkdf::expandLabel($hash, $secret, 'quic key', '', $suite->keyLength()),
            Hkdf::expandLabel($hash, $secret, 'quic iv', '', 12),
            Hkdf::expandLabel($hash, $secret, 'quic hp', '', $suite->keyLength()),
        );
    }

    public function next(): self
    {
        $next = self::derive(
            $this->suite,
            Hkdf::expandLabel($this->suite->hash(), $this->secret, 'quic ku', '', $this->suite->hashLength()),
        );

        return new self($next->suite, $next->secret, $next->key, $next->iv, $this->hp);
    }

    public function seal(int $packetNumber, string $header, string $payload): string
    {
        $tag = '';
        $ciphertext = (string) openssl_encrypt(
            $payload,
            $this->suite->aead(),
            $this->key,
            OPENSSL_RAW_DATA,
            $this->nonce($packetNumber),
            $tag,
            $header,
            self::TAG_LENGTH,
        );

        return $ciphertext . $tag;
    }

    public function open(int $packetNumber, string $header, string $ciphertext): ?string
    {
        if (\strlen($ciphertext) < self::TAG_LENGTH) {
            return null;
        }

        $plaintext = openssl_decrypt(
            substr($ciphertext, 0, -self::TAG_LENGTH),
            $this->suite->aead(),
            $this->key,
            OPENSSL_RAW_DATA,
            $this->nonce($packetNumber),
            substr($ciphertext, -self::TAG_LENGTH),
            $header,
        );
        OpenSslErrors::drain();

        return $plaintext === false ? null : $plaintext;
    }

    public function mask(string $sample): string
    {
        if (\strlen($sample) !== 16) {
            throw new LogicException(sprintf('A header protection sample is exactly 16 bytes, got %d; check that the packet is long enough before sampling it.', \strlen($sample)));
        }

        $mask = (string) ($this->suite === CipherSuite::ChaCha20Poly1305Sha256
            ? openssl_encrypt("\0\0\0\0\0", 'chacha20', $this->hp, OPENSSL_RAW_DATA, $sample)
            : openssl_encrypt($sample, $this->suite->headerProtection(), $this->hp, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING));

        return substr($mask, 0, 5);
    }

    private function nonce(int $packetNumber): string
    {
        return $this->iv ^ str_pad(pack('J', $packetNumber), 12, "\0", STR_PAD_LEFT);
    }
}
