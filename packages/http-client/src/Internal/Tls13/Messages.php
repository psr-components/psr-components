<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
final class Messages
{
    private const int HEADER = 4;
    private const int MAX_BODY = 65_536;
    private const string CHANGE_CIPHER_SPEC = "\x14\x03\x03";

    /** @return list<array{HandshakeType, string}> */
    public static function split(string &$buffer): array
    {
        $messages = [];
        $offset = 0;
        $available = strlen($buffer);

        while ($available - $offset >= self::HEADER) {
            if (substr($buffer, $offset, 3) === self::CHANGE_CIPHER_SPEC) {
                throw new HandshakeFailure(Alert::UnexpectedMessage, 'the server sent a TLS ChangeCipherSpec record, which QUIC never carries');
            }

            $type = HandshakeType::tryFrom(ord($buffer[$offset]));

            if ($type === null || $type === HandshakeType::MessageHash) {
                throw new HandshakeFailure(Alert::DecodeError, sprintf('the server sent handshake message type %d, which no TLS 1.3 server sends', ord($buffer[$offset])));
            }

            $length = (ord($buffer[$offset + 1]) << 16) | (ord($buffer[$offset + 2]) << 8) | ord($buffer[$offset + 3]);

            if ($length > self::MAX_BODY) {
                throw new HandshakeFailure(Alert::DecodeError, sprintf('the server sent a handshake message of %d bytes, above the limit of %d', $length, self::MAX_BODY));
            }

            if ($available - $offset - self::HEADER < $length) {
                break;
            }

            $messages[] = [$type, substr($buffer, $offset + self::HEADER, $length)];
            $offset += self::HEADER + $length;
        }

        $buffer = substr($buffer, $offset);

        return $messages;
    }
}
