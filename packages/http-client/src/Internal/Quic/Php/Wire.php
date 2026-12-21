<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use LogicException;

/**
 * @internal
 */
final class Wire
{
    public const int MAX_VARINT = 4_611_686_018_427_387_903;

    public static function varint(int $value): string
    {
        return match (self::varintLength($value)) {
            1 => chr($value & 0xff),
            2 => pack('n', 0x4000 | $value),
            4 => pack('N', 0x80000000 | $value),
            default => pack('J', $value | (3 << 62)),
        };
    }

    public static function varintLength(int $value): int
    {
        return match (true) {
            $value < 0, $value > self::MAX_VARINT => throw new LogicException(sprintf('%d cannot be a QUIC variable-length integer; keep it between 0 and 2^62 - 1.', $value)),
            $value < 0x40 => 1,
            $value < 0x4000 => 2,
            $value < 0x40000000 => 4,
            default => 8,
        };
    }

    public static function vector(string $bytes): string
    {
        return self::varint(strlen($bytes)) . $bytes;
    }
}
