<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\AltSvc;

/**
 * @internal
 */
final readonly class Header
{
    public const int MAX_LENGTH = 4096;
    public const int MAX_ALTERNATIVES = 16;
    public const int DEFAULT_MAX_AGE = 86_400;
    public const int MAX_AGE = 2_592_000;

    private const string TOKEN = '!#$%&\'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    private const string REG_NAME = '!$&\'()*+,;=%-._~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    public static function parse(string $value): ?Advertisement
    {
        $length = \strlen($value);

        if ($length > self::MAX_LENGTH) {
            return null;
        }

        if (trim($value, " \t") === 'clear') {
            return new Advertisement(true, []);
        }

        $alternatives = [];
        $count = 0;
        $position = 0;

        while (true) {
            self::skipWhitespace($value, $position);

            if ($position >= $length) {
                break;
            }

            if ($value[$position] === ',') {
                ++$position;

                continue;
            }

            $alternative = self::alternative($value, $position);

            if (!$alternative instanceof Alternative) {
                return null;
            }

            if (++$count <= self::MAX_ALTERNATIVES) {
                $alternatives[] = $alternative;
            }

            self::skipWhitespace($value, $position);

            if ($position < $length && $value[$position] !== ',') {
                return null;
            }
        }

        return $count === 0 ? null : new Advertisement(false, $alternatives);
    }

    private static function alternative(string $value, int &$position): ?Alternative
    {
        $protocol = self::token($value, $position);

        if ($protocol === null || !self::equals($value, $position)) {
            return null;
        }

        $protocol = self::percentDecode($protocol);
        $authority = self::quotedString($value, $position);

        if ($protocol === null || $authority === null) {
            return null;
        }

        $endpoint = self::authority($authority);

        if ($endpoint === null) {
            return null;
        }

        $maxAge = self::DEFAULT_MAX_AGE;
        $length = \strlen($value);

        while (true) {
            self::skipWhitespace($value, $position);

            if ($position >= $length || $value[$position] !== ';') {
                break;
            }

            ++$position;
            self::skipWhitespace($value, $position);
            $name = self::token($value, $position);

            if ($name === null || !self::equals($value, $position)) {
                return null;
            }

            $parameter = $position < $length && $value[$position] === '"' ? self::quotedString($value, $position) : self::token($value, $position);

            if ($parameter === null) {
                return null;
            }

            if (strtolower($name) === 'ma') {
                if (!self::digits($parameter)) {
                    return null;
                }

                $maxAge = \strlen(ltrim($parameter, '0')) > 7 ? self::MAX_AGE : min((int) $parameter, self::MAX_AGE);
            }
        }

        return new Alternative($protocol, $endpoint[0], $endpoint[1], $maxAge);
    }

    private static function digits(string $value): bool
    {
        return $value !== '' && strspn($value, '0123456789') === \strlen($value);
    }

    private static function skipWhitespace(string $value, int &$position): void
    {
        $position += strspn($value, " \t", $position);
    }

    private static function token(string $value, int &$position): ?string
    {
        $length = strspn($value, self::TOKEN, $position);

        if ($length === 0) {
            return null;
        }

        $token = substr($value, $position, $length);
        $position += $length;

        return $token;
    }

    private static function equals(string $value, int &$position): bool
    {
        self::skipWhitespace($value, $position);

        if (($value[$position] ?? '') !== '=') {
            return false;
        }

        ++$position;
        self::skipWhitespace($value, $position);

        return true;
    }

    private static function percentDecode(string $token): ?string
    {
        $decoded = '';
        $length = \strlen($token);

        for ($index = 0; $index < $length; ++$index) {
            if ($token[$index] !== '%') {
                $decoded .= $token[$index];

                continue;
            }

            $hex = substr($token, $index + 1, 2);

            if (\strlen($hex) !== 2 || strspn($hex, '0123456789abcdefABCDEF') !== 2) {
                return null;
            }

            $decoded .= pack('H2', $hex);
            $index += 2;
        }

        return $decoded;
    }

    private static function quotedString(string $value, int &$position): ?string
    {
        if (($value[$position] ?? '') !== '"') {
            return null;
        }

        $length = \strlen($value);
        $decoded = '';

        for ($index = $position + 1; $index < $length; ++$index) {
            $character = $value[$index];

            if ($character === '"') {
                $position = $index + 1;

                return $decoded;
            }

            if ($character === '\\') {
                if (++$index >= $length) {
                    return null;
                }

                $character = $value[$index];
            }

            $code = \ord($character[0]);

            if (($code < 0x20 && $character !== "\t") || $code === 0x7f) {
                return null;
            }

            $decoded .= $character;
        }

        return null;
    }

    /** @return array{string, int}|null */
    private static function authority(string $authority): ?array
    {
        $colon = strrpos($authority, ':');

        if ($colon === false) {
            return null;
        }

        $digits = substr($authority, $colon + 1);

        if (!self::digits($digits) || \strlen($digits) > 5 || (int) $digits < 1 || (int) $digits > 65_535) {
            return null;
        }

        $host = substr($authority, 0, $colon);

        if ($host !== '' && $host[0] === '[') {
            $address = substr($host, 1, -1);

            return str_ends_with($host, ']') && \strlen((string) inet_pton($address)) === 16 ? [$address, (int) $digits] : null;
        }

        return strspn($host, self::REG_NAME) === \strlen($host) ? [$host, (int) $digits] : null;
    }
}
