<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic;

use LogicException;

/**
 * @internal
 */
final class VarInt
{
    public const int MAX = 4_611_686_018_427_387_903;

    public static function encode(int $value): string
    {
        return match (self::length($value)) {
            1 => chr($value & 0xff),
            2 => pack('n', 0x4000 | $value),
            4 => pack('N', 0x80000000 | $value),
            default => pack('J', $value | (3 << 62)),
        };
    }

    public static function length(int $value): int
    {
        return match (true) {
            $value < 0, $value > self::MAX => throw new LogicException(sprintf('%d cannot be a QUIC variable-length integer; keep it between 0 and 2^62 - 1.', $value)),
            $value < 0x40 => 1,
            $value < 0x4000 => 2,
            $value < 0x40000000 => 4,
            default => 8,
        };
    }

    public static function read(string $bytes, int &$offset): ?int
    {
        if ($offset >= strlen($bytes)) {
            return null;
        }

        $first = ord($bytes[$offset]);
        $length = 1 << ($first >> 6);

        if ($offset + $length > strlen($bytes)) {
            return null;
        }

        $value = $first & 0x3f;

        for ($i = 1; $i < $length; ++$i) {
            $value = ($value << 8) | ord($bytes[$offset + $i]);
        }

        $offset += $length;

        return $value;
    }
}
