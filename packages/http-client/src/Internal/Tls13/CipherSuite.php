<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
enum CipherSuite: int
{
    case Aes128GcmSha256 = 0x1301;
    case Aes256GcmSha384 = 0x1302;
    case ChaCha20Poly1305Sha256 = 0x1303;

    public function hash(): string
    {
        return match ($this) {
            self::Aes128GcmSha256 => 'sha256',
            self::Aes256GcmSha384 => 'sha384',
            self::ChaCha20Poly1305Sha256 => 'sha256',
        };
    }

    public function hashLength(): int
    {
        return match ($this) {
            self::Aes128GcmSha256 => 32,
            self::Aes256GcmSha384 => 48,
            self::ChaCha20Poly1305Sha256 => 32,
        };
    }

    public function keyLength(): int
    {
        return match ($this) {
            self::Aes128GcmSha256 => 16,
            self::Aes256GcmSha384 => 32,
            self::ChaCha20Poly1305Sha256 => 32,
        };
    }

    public function integrityLimit(): int
    {
        return match ($this) {
            self::Aes128GcmSha256 => 2 ** 52,
            self::Aes256GcmSha384 => 2 ** 52,
            self::ChaCha20Poly1305Sha256 => 2 ** 36,
        };
    }

    public function aead(): string
    {
        return match ($this) {
            self::Aes128GcmSha256 => 'aes-128-gcm',
            self::Aes256GcmSha384 => 'aes-256-gcm',
            self::ChaCha20Poly1305Sha256 => 'chacha20-poly1305',
        };
    }

    public function headerProtection(): string
    {
        return match ($this) {
            self::Aes128GcmSha256 => 'aes-128-ecb',
            self::Aes256GcmSha384 => 'aes-256-ecb',
            self::ChaCha20Poly1305Sha256 => 'chacha20',
        };
    }
}
