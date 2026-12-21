<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use PsrComponents\Http\Client\Internal\Quic\VarInt;

/**
 * @internal
 */
final class Wire
{
    public const int MAX_VARINT = VarInt::MAX;

    public static function vector(string $bytes): string
    {
        return VarInt::encode(strlen($bytes)) . $bytes;
    }
}
