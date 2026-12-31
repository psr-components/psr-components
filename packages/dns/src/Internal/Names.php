<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use PsrComponents\Dns\Exceptions\InvalidName;

/** @internal */
final class Names
{
    private const string UNPRINTED = '/[^\x21-\x2d\x2f-\x5b\x5d-\x7e]/';

    /** @psalm-taint-escape unserialize */
    public static function ascii(string $name): string
    {
        if (preg_match('/\A(?:[A-Za-z0-9_-]{1,63}\.)*[A-Za-z0-9_-]{1,63}\.?\z/', $name) === 1 && \strlen(rtrim($name, '.')) <= 253) {
            return str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
        }

        if ($name === '') {
            throw new InvalidName($name, 'is empty');
        }

        if ($name === '.') {
            return '.';
        }

        $checked = preg_match('/[^\x00-\x7f]/', $name) === 1 ? Idn::ascii($name) : $name;

        if (str_ends_with($checked, '.')) {
            $checked = substr($checked, 0, -1);
        }

        $fault = self::fault($checked);

        if ($fault !== null) {
            throw new InvalidName($name, $fault);
        }

        return $checked;
    }

    public static function valid(string $name): bool
    {
        return $name === '.' || self::fault($name) === null;
    }

    public static function canonical(string $text): ?string
    {
        $escapes = strspn(strrev(substr($text, 0, -1)), '\\');
        $bare = $text !== '.' && str_ends_with($text, '.') && $escapes % 2 === 0 ? substr($text, 0, -1) : $text;

        try {
            return self::read(self::wire($bare), 0)[0];
        } catch (InvalidName) {
            return null;
        }
    }

    public static function wire(string $name): string
    {
        if ($name === '.') {
            return "\x00";
        }

        $labels = str_contains($name, '\\') ? self::unescape($name) : explode('.', $name);
        $wire = '';

        foreach ($labels as $label) {
            $length = \strlen($label);

            if ($length === 0) {
                throw new InvalidName($name, 'has an empty label');
            }

            if ($length > 63) {
                throw new InvalidName($name, 'has a label longer than 63 bytes');
            }

            $wire .= \chr($length) . $label;
        }

        if (\strlen($wire) > 254) {
            throw new InvalidName($name, 'is longer than 255 bytes on the wire');
        }

        return $wire . "\x00";
    }

    /** @return array{string, int} */
    public static function read(string $message, int $offset): array
    {
        $end = \strlen($message);
        $floor = $offset;
        $at = $offset;
        $after = null;
        $pointers = 0;
        $wire = 1;
        $labels = [];

        while (true) {
            if ($at >= $end) {
                throw new Malformed('a name runs past the end of the message');
            }

            $length = \ord($message[$at]);

            if ($length === 0) {
                return [$labels === [] ? '.' : implode('.', $labels), $after ?? $at + 1];
            }

            if ($length >= 0xc0) {
                if ($at + 1 >= $end) {
                    throw new Malformed('a compression pointer is cut off at the end of the message');
                }

                $target = (($length & 0x3f) << 8) | \ord($message[$at + 1]);

                if ($target >= $floor) {
                    throw new Malformed('a compression pointer does not point back to an earlier name');
                }

                if (++$pointers > 127) {
                    throw new Malformed('a name follows too many compression pointers');
                }

                $after ??= $at + 2;
                $floor = $target;
                $at = $target;

                continue;
            }

            if ($length > 63) {
                throw new Malformed('a label has a reserved type');
            }

            if ($at + 1 + $length > $end) {
                throw new Malformed('a label runs past the end of the message');
            }

            $wire += 1 + $length;

            if ($wire > 255) {
                throw new Malformed('a name is longer than 255 bytes');
            }

            $labels[] = self::escape(substr($message, $at + 1, $length));
            $at += 1 + $length;
        }
    }

    public static function same(string $one, string $other): bool
    {
        return strcasecmp($one, $other) === 0;
    }

    private static function fault(string $name): ?string
    {
        if (preg_match('/[^A-Za-z0-9_.-]/', $name) === 1) {
            return 'has characters other than letters, digits, hyphens and underscores';
        }

        if (\strlen($name) > 253) {
            return 'is longer than 253 characters';
        }

        foreach (explode('.', $name) as $label) {
            if ($label === '') {
                return 'has an empty label';
            }

            if (\strlen($label) > 63) {
                return 'has a label longer than 63 characters';
            }
        }

        return null;
    }

    private static function escape(string $label): string
    {
        if (preg_match(self::UNPRINTED, $label) !== 1) {
            return $label;
        }

        return (string) preg_replace_callback(
            self::UNPRINTED,
            static fn(array $byte): string => match ($byte[0]) {
                '.', '\\' => '\\' . $byte[0],
                default => \sprintf('\\%03d', \ord($byte[0])),
            },
            $label,
        );
    }

    /** @return list<string> */
    private static function unescape(string $name): array
    {
        $labels = [];
        $label = '';
        $length = \strlen($name);

        for ($at = 0; $at < $length; ++$at) {
            $char = $name[$at];

            if ($char === '.') {
                $labels[] = $label;
                $label = '';
            } elseif ($char !== '\\') {
                $label .= $char;
            } elseif (preg_match('/\G\d{3}/', $name, $digits, 0, $at + 1) === 1) {
                if ((int) $digits[0] > 255) {
                    throw new InvalidName($name, 'has an escape above \255');
                }

                $label .= \sprintf('%c', $digits[0]);
                $at += 3;
            } elseif ($at + 1 < $length) {
                $label .= $name[++$at];
            } else {
                throw new InvalidName($name, 'ends in a backslash that escapes nothing');
            }
        }

        $labels[] = $label;

        return $labels;
    }
}
