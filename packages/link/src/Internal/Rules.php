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

    private const int REMEMBERED = 256;

    /** @var array<array-key, string> */
    public static array $rels = [];

    /** @var array<array-key, true> */
    public static array $names = [];

    public static function isRel(string $rel): bool
    {
        return isset(self::$rels[$rel]) || ($rel !== '' && preg_match('/[\x00-\x20\x7f",;]/u', $rel) === 0);
    }

    public static function isName(string $name): bool
    {
        return isset(self::$names[$name]) || ($name !== '' && strspn($name, self::TOKEN) === \strlen($name) && strcasecmp($name, 'rel') !== 0 && !str_ends_with($name, '*'));
    }

    public static function isText(string $text): bool
    {
        return preg_match('/[\r\n\0]/u', $text) === 0;
    }

    public static function rel(string $rel): string
    {
        if (isset(self::$rels[$rel])) {
            return self::$rels[$rel];
        }

        if (!self::isRel($rel)) {
            throw new InvalidLink(null, \sprintf('The relation "%s" can\'t be written in a Link header: a relation must be non-empty and hold no spaces, control characters, quotes, commas or semicolons, in valid UTF-8. Pass each relation separately.', self::shown($rel)));
        }

        $canonical = self::canonical($rel);

        if ((string) (int) $rel === $rel) {
            return $canonical;
        }

        if (\count(self::$rels) >= self::REMEMBERED) {
            self::$rels = [];
        }

        return self::$rels[$rel] = $canonical;
    }

    public static function canonical(string $rel): string
    {
        return str_contains($rel, ':') ? $rel : strtolower($rel);
    }

    public static function href(string $href): string
    {
        self::text($href, null);

        return $href;
    }

    /**
     * @return string|int|float|bool|list<string|int|float|bool>
     */
    public static function attribute(string $name, mixed $value): string|int|float|bool|array
    {
        if (!isset(self::$names[$name])) {
            self::name($name);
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

    private static function name(string $name): void
    {
        if ($name === '' || strspn($name, self::TOKEN) !== \strlen($name)) {
            throw new InvalidLink($name, \sprintf('The attribute name "%s" isn\'t an HTTP token, so a Link header can\'t carry it. Use letters, digits and !#$%%&\'*+-.^_`|~ only.', self::shown($name)));
        }

        if (strcasecmp($name, 'rel') === 0) {
            throw new InvalidLink($name, "Relations aren't attributes. Use withRel() to add a relation.");
        }

        if (str_ends_with($name, '*')) {
            throw new InvalidLink($name, \sprintf('The attribute name "%s" ends in *, which the Link header reserves for encoded values. Set "%s" instead; non-ASCII values are encoded for you.', $name, substr($name, 0, -1)));
        }

        if (\count(self::$names) >= self::REMEMBERED) {
            self::$names = [];
        }

        self::$names[$name] = true;
    }

    private static function scalar(string $name, mixed $value): string|int|float|bool
    {
        if (\is_string($value)) {
            self::text($value, $name);

            return $value;
        }

        if ($value instanceof Stringable) {
            $value = (string) $value;
            self::text($value, $name);

            return $value;
        }

        if (\is_float($value) && !is_finite($value)) {
            throw new InvalidLink($name, \sprintf('The value of "%s" is %s, which a Link header can\'t carry. Pass a finite number.', $name, Normal::float($value)));
        }

        if (\is_int($value) || \is_float($value) || \is_bool($value)) {
            return $value;
        }

        throw new InvalidLink($name, \sprintf('The value of "%s" is %s; a link attribute takes a string, Stringable, int, float, bool, or a list of those.', $name, get_debug_type($value)));
    }

    private static function text(string $text, ?string $attribute): void
    {
        if (preg_match('/[\r\n\0]/u', $text) === 0) {
            return;
        }

        $subject = $attribute === null ? 'The href' : \sprintf('The value of "%s"', $attribute);

        if (strpbrk($text, "\r\n\0") !== false) {
            throw new InvalidLink($attribute, \sprintf('%s holds a line break or NUL byte, which could inject another header. Remove it.', $subject));
        }

        throw new InvalidLink($attribute, \sprintf("%s isn't valid UTF-8. Convert it to UTF-8 first.", $subject));
    }

    private static function shown(string $text): string
    {
        return addcslashes($text, "\0..\37\177");
    }
}
