<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use PsrComponents\Http\Client\Internal\Quic\Php\Keys;

final class Forge
{
    public static function protect(Keys $keys, string $header, int $packetNumber, string $payload): string
    {
        $sealed = $keys->seal($packetNumber, $header, $payload);
        $mask = $keys->mask(substr($sealed, 3, 16));
        $first = \ord($header[0]);
        $header[0] = \chr($first ^ (\ord($mask[0]) & (($first & 0x80) !== 0 ? 0x0f : 0x1f)));
        $header[\strlen($header) - 1] = \chr(\ord($header[\strlen($header) - 1]) ^ \ord($mask[1]));

        return $header . $sealed;
    }
}
