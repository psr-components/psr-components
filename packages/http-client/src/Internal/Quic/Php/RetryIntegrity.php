<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
final class RetryIntegrity
{
    private const string KEY = 'be0c690b9f66575a1d766b54e368c84e';

    private const string NONCE = '461599d35d632bf2239825bb';

    private const int TAG_LENGTH = 16;

    public static function tag(string $originalDestinationConnectionId, string $retryWithoutTag): string
    {
        $tag = '';
        openssl_encrypt(
            '',
            'aes-128-gcm',
            (string) hex2bin(self::KEY),
            OPENSSL_RAW_DATA,
            (string) hex2bin(self::NONCE),
            $tag,
            pack('C', \strlen($originalDestinationConnectionId)) . $originalDestinationConnectionId . $retryWithoutTag,
            self::TAG_LENGTH,
        );

        return $tag;
    }

    public static function verify(string $originalDestinationConnectionId, string $retryPacket): bool
    {
        if (\strlen($retryPacket) < self::TAG_LENGTH) {
            return false;
        }

        return hash_equals(
            self::tag($originalDestinationConnectionId, substr($retryPacket, 0, -self::TAG_LENGTH)),
            substr($retryPacket, -self::TAG_LENGTH),
        );
    }
}
