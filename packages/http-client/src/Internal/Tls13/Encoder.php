<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

use LogicException;

/**
 * @internal
 */
final class Encoder
{
    public static function vector(int $width, string $bytes): string
    {
        $maximum = (1 << (8 * $width)) - 1;

        if (\strlen($bytes) > $maximum) {
            throw new LogicException(\sprintf('A TLS vector with a %d-byte length holds at most %d bytes, not %d bytes.', $width, $maximum, \strlen($bytes)));
        }

        return substr(pack('N', \strlen($bytes)), 4 - $width) . $bytes;
    }

    public static function message(HandshakeType $type, string $body): string
    {
        return \chr($type->value) . self::vector(3, $body);
    }

    public static function extension(int $type, string $data): string
    {
        return pack('n', $type) . self::vector(2, $data);
    }
}
