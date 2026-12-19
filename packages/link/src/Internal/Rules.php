<?php

declare(strict_types=1);

namespace PsrComponents\Link\Internal;

use PsrComponents\Link\Exceptions\InvalidLink;
use Stringable;

/**
 * @internal
 */
final class Rules
{
    public const string TOKEN = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";

    public static function isRel(string $rel): bool
    {
        return $rel !== '' && preg_match('/[\x00-\x20\x7f",;]/', $rel) !== 1 && self::utf8($rel);
    }

    public static function isName(string $name): bool
    {
        return $name !== '' && strspn($name, self::TOKEN) === \strlen($name) && strcasecmp($name, 'rel') !== 0 && !str_ends_with($name, '*');
    }

    public static function isText(string $text): bool
    {
        return strpbrk($text, "\r\n\0") === false && self::utf8($text);
    }

    public static function rel(string $rel): string
    {
        if (!self::isRel($rel)) {
            throw new InvalidLink(\sprintf('The relation "%s" can\'t be written in a Link header: a relation must be non-empty and hold no spaces, control characters, quotes, commas or semicolons, in valid UTF-8. Pass each relation separately.', self::shown($rel)));
        }

        return self::canonical($rel);
    }

    public static function canonical(string $rel): string
    {
        return str_contains($rel, ':') ? $rel : strtolower($rel);
    }

    public static function href(string $href): string
    {
        self::text($href, 'The href', null);

        return $href;
    }

    /**
     * @return string|int|float|bool|list<string|int|float|bool>
     */
    public static function attribute(string $name, mixed $value): string|int|float|bool|array
    {
        if ($name === '' || strspn($name, self::TOKEN) !== \strlen($name)) {
            throw new InvalidLink(\sprintf('The attribute name "%s" isn\'t an HTTP token, so a Link header can\'t carry it. Use letters, digits and !#$%%&\'*+-.^_`|~ only.', self::shown($name)), $name);
        }

        if (strcasecmp($name, 'rel') === 0) {
            throw new InvalidLink("Relations aren't attributes. Use withRel() to add a relation.", $name);
        }

        if (str_ends_with($name, '*')) {
            throw new InvalidLink(\sprintf('The attribute name "%s" ends in *, which the Link header reserves for encoded values. Set "%s" instead; non-ASCII values are encoded for you.', $name, substr($name, 0, -1)), $name);
        }

        if (!\is_array($value)) {
            return self::scalar($name, $value);
        }

        $list = [];

        foreach ($value as $item) {
            $list[] = self::scalar($name, $item);
        }

        return $list;
    }

    private static function scalar(string $name, mixed $value): string|int|float|bool
    {
        if ($value instanceof Stringable) {
            $value = (string) $value;
        }

        if (\is_string($value)) {
            self::text($value, \sprintf('The value of "%s"', $name), $name);

            return $value;
        }

        if (\is_int($value) || \is_float($value) || \is_bool($value)) {
            return $value;
        }

        throw new InvalidLink(\sprintf('The value of "%s" is %s; a link attribute takes a string, Stringable, int, float, bool, or a list of those.', $name, get_debug_type($value)), $name);
    }

    private static function text(string $text, string $subject, ?string $attribute): void
    {
        if (strpbrk($text, "\r\n\0") !== false) {
            throw new InvalidLink(\sprintf('%s holds a line break or NUL byte, which could inject another header. Remove it.', $subject), $attribute);
        }

        if (!self::utf8($text)) {
            throw new InvalidLink(\sprintf("%s isn't valid UTF-8. Convert it to UTF-8 first.", $subject), $attribute);
        }
    }

    private static function utf8(string $text): bool
    {
        return preg_match('//u', $text) === 1;
    }

    private static function shown(string $text): string
    {
        return addcslashes($text, "\0..\37\177");
    }
}
