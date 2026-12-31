<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\NetworkFailure;

/**
 * @internal
 */
final class Host
{
    private const string CONTROL = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\x20\x7f";

    private const string ZONE = '/\A[A-Za-z0-9._-]{1,32}\z/';

    public static function bare(string $host): string
    {
        return self::of($host) ?? throw new Failure(NetworkFailure::Resolve, strpbrk($host, self::CONTROL) === false
            ? sprintf('%s is not a host the client can connect to: brackets hold only an IPv6 address, as in [2001:db8::1], with an optional zone of 1 to 32 letters, digits, dots, hyphens and underscores after %%25 or %%, as in [fe80::1%%25en0]. Write a host name or an IPv4 address without brackets', Quote::text($host))
            : sprintf('%s holds a control character or a space, which no host name or IP address holds. Check the URI', Quote::text($host)));
    }

    public static function of(string $host): ?string
    {
        if (strpbrk($host, self::CONTROL) !== false) {
            return null;
        }

        if (strpbrk($host, '[]') === false) {
            return self::zoned($host);
        }

        $inner = self::zoned(substr($host, 1, -1));

        return $host[0] === '[' && $host[-1] === ']' && strpbrk($inner, '[]') === false && str_contains($inner, ':') && self::address($inner) ? $inner : null;
    }

    public static function address(string $text): bool
    {
        if (str_contains($text, "\0")) {
            return false;
        }

        $cut = strpos($text, '%');

        if ($cut !== false) {
            return self::ipv6(substr($text, 0, $cut)) && preg_match(self::ZONE, substr($text, $cut + 1)) === 1;
        }

        return str_contains($text, ':') ? self::ipv6($text) : self::canonical($text);
    }

    private static function zoned(string $host): string
    {
        $cut = strpos($host, '%25');

        if ($cut === false || $cut !== strpos($host, '%')) {
            return $host;
        }

        $zone = substr($host, $cut + 3);

        return preg_match(self::ZONE, $zone) === 1 && self::ipv6(substr($host, 0, $cut)) ? substr($host, 0, $cut) . '%' . $zone : $host;
    }

    private static function ipv6(string $text): bool
    {
        return strlen((string) inet_pton($text)) === 16 && (!str_contains($text, '.') || self::canonical(substr($text, (int) strrpos($text, ':') + 1)));
    }

    private static function canonical(string $text): bool
    {
        $packed = inet_pton($text);

        return $packed !== false && strlen($packed) === 4 && inet_ntop($packed) === $text;
    }
}
