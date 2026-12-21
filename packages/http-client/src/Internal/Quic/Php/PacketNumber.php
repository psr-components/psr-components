<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
final class PacketNumber
{
    public static function encode(int $full, int $largestAcked): string
    {
        $bits = strlen(decbin($full - $largestAcked)) + 1;
        $length = min(4, intdiv($bits + 7, 8));

        return substr(pack('N', $full & 0xffffffff), 4 - $length);
    }

    public static function decode(int $truncated, int $bits, int $expected): int
    {
        $window = 1 << $bits;
        $half = $window >> 1;
        $candidate = ($expected & ~($window - 1)) | $truncated;

        return match (true) {
            $candidate <= $expected - $half && $candidate < (1 << 62) - $window => $candidate + $window,
            $candidate > $expected + $half && $candidate >= $window => $candidate - $window,
            default => $candidate,
        };
    }
}
