<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use PsrComponents\Dns\Exceptions\InvalidName;
use PsrComponents\Dns\Exceptions\InvalidOption;

/** @internal */
final class Fields
{
    private const string OCTET = '(?:25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])';

    private const string IPV4 = '(?:' . self::OCTET . '\.){3}' . self::OCTET;

    public static function name(string $argument, string $name): string
    {
        try {
            return Names::ascii($name);
        } catch (InvalidName $exception) {
            throw new InvalidOption($argument, 'is a name that ' . $exception->reason);
        }
    }

    /** @param 16|32 $bits */
    public static function number(string $argument, int $value, int $bits): int
    {
        $most = (1 << $bits) - 1;

        if ($value < 0 || $value > $most) {
            throw self::outside($argument, $value, $most);
        }

        return $value;
    }

    public static function byte(string $argument, int $value): string
    {
        if ($value < 0 || $value > 255) {
            throw self::outside($argument, $value, 255);
        }

        return \chr($value);
    }

    public static function ttl(int $ttl): int
    {
        if ($ttl < 0 || $ttl > 0x7fffffff) {
            throw self::outside('ttl', $ttl, 0x7fffffff);
        }

        return $ttl;
    }

    public static function address(string $argument, string $address, bool $six, string $verb = 'is'): string
    {
        $pattern = $six ? '/\A(?:[0-9A-Fa-f:]*:[0-9A-Fa-f:]*|[0-9A-Fa-f:]*:' . self::IPV4 . ')\z/' : '/\A' . self::IPV4 . '\z/';
        $packed = preg_match($pattern, $address) === 1 ? inet_pton($address) : false;

        if ($packed === false || \strlen($packed) !== ($six ? 16 : 4)) {
            throw new InvalidOption($argument, \sprintf('%s %s, which is not an IPv%d address', $verb, Text::shown($address), $six ? 6 : 4));
        }

        return $packed;
    }

    public static function string(string $argument, string $value, string $reason = 'is longer than 255 bytes'): string
    {
        if (\strlen($value) > 255) {
            throw new InvalidOption($argument, $reason);
        }

        return \chr(\strlen($value)) . $value;
    }

    public static function data(string $argument, string $data): string
    {
        if (\strlen($data) > 0xffff) {
            throw new InvalidOption($argument, 'makes the data longer than 65,535 bytes');
        }

        return $data;
    }

    private static function outside(string $argument, int $value, int $most): InvalidOption
    {
        return new InvalidOption($argument, \sprintf('is %d, outside 0 to %s', $value, number_format($most)));
    }
}
