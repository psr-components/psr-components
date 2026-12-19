<?php

declare(strict_types=1);

namespace PsrComponents\Link\Internal;

use PsrComponents\Link\Link;

/**
 * @internal
 */
final class Parser
{
    /**
     * @return list<Link>
     */
    public static function parse(string $header, ?string $base): array
    {
        $links = [];
        $length = \strlen($header);
        $at = 0;

        while (true) {
            $at += strspn($header, " \t,", $at);

            if ($at >= $length) {
                return $links;
            }

            if ($header[$at] !== '<') {
                $at = self::skip($header, $at, $length);

                continue;
            }

            $close = $at + 1 + strcspn($header, '<>', $at + 1);

            if ($close >= $length) {
                return $links;
            }

            if ($header[$close] === '<') {
                $at = $close;

                continue;
            }

            $href = substr($header, $at + 1, $close - $at - 1);
            $at = $close + 1;
            $rel = null;
            $params = [];

            while (true) {
                $at += strspn($header, " \t", $at);

                if ($at >= $length || $header[$at] === ',') {
                    break;
                }

                if ($header[$at] !== ';') {
                    $at = self::skip($header, $at, $length);

                    continue 2;
                }

                $at += 1 + strspn($header, " \t", $at + 1);
                $size = strspn($header, Rules::TOKEN, $at);

                if ($size === 0) {
                    if ($at < $length && $header[$at] !== ',' && $header[$at] !== ';') {
                        $at = self::skip($header, $at, $length);

                        continue 2;
                    }

                    continue;
                }

                $name = strtolower(substr($header, $at, $size));
                $at += $size;
                $at += strspn($header, " \t", $at);
                $value = true;

                if ($at < $length && $header[$at] === '=') {
                    $at += 1 + strspn($header, " \t", $at + 1);

                    if ($at < $length && $header[$at] === '"') {
                        $value = self::quoted($header, $at, $length);

                        if ($value === null) {
                            return $links;
                        }
                    } else {
                        $size = strcspn($header, " \t;,", $at);
                        $value = substr($header, $at, $size);
                        $at += $size;
                    }
                }

                if ($name === 'rel') {
                    $rel ??= $value;
                } elseif (str_ends_with($name, '*')) {
                    $params[substr($name, 0, -1)][1][] = $value;
                } else {
                    $params[$name][0][] = $value;
                }
            }

            $link = self::link($href, $rel, $params, $base);

            if ($link instanceof \PsrComponents\Link\Link) {
                $links[] = $link;
            }
        }
    }

    /**
     * @param array<array-key, array{0?: list<string|true>, 1?: list<string|true>}> $params
     */
    private static function link(string $href, string|true|null $rel, array $params, ?string $base): ?Link
    {
        if (!\is_string($rel)) {
            return null;
        }

        $rels = [];

        foreach (explode(' ', strtr($rel, "\t\r\n", '   ')) as $one) {
            if (Rules::isRel($one)) {
                $rels[] = $one;
            }
        }

        if ($rels === []) {
            return null;
        }

        $attributes = [];

        foreach ($params as $name => $values) {
            $name = (string) $name;
            $kept = [];

            foreach ($values[1] ?? [] as $value) {
                $decoded = \is_string($value) ? self::decode($value) : null;

                if ($decoded !== null) {
                    $kept[] = $decoded;
                }
            }

            if ($kept === []) {
                foreach ($values[0] ?? [] as $value) {
                    if ($value === true || Rules::isText($value)) {
                        $kept[] = $value;
                    }
                }
            }

            if ($kept !== [] && Rules::isName($name)) {
                $attributes[$name] = \count($kept) === 1 ? $kept[0] : $kept;
            }
        }

        $href = Uri::encode($href);

        return new Link($base === null ? $href : Resolver::resolve($href, $base), $rels, $attributes);
    }

    private static function decode(string $value): ?string
    {
        if (preg_match("/^([^']*)'[^']*'(.*)$/sD", $value, $match) !== 1 || strcasecmp($match[1], 'UTF-8') !== 0) {
            return null;
        }

        $text = rawurldecode($match[2]);

        return Rules::isText($text) ? $text : null;
    }

    private static function quoted(string $header, int &$at, int $length): ?string
    {
        $value = '';
        $at++;

        while (true) {
            $size = strcspn($header, '"\\', $at);
            $value .= substr($header, $at, $size);
            $at += $size;

            if ($at >= $length) {
                return null;
            }

            if ($header[$at] === '"') {
                $at++;

                return $value;
            }

            if ($at + 1 >= $length) {
                return null;
            }

            $value .= $header[$at + 1];
            $at += 2;
        }
    }

    private static function skip(string $header, int $at, int $length): int
    {
        while (true) {
            $at += strcspn($header, ',"', $at);

            if ($at >= $length) {
                return $length;
            }

            if ($header[$at] === ',') {
                return $at + 1;
            }

            if (self::quoted($header, $at, $length) === null) {
                return $length;
            }
        }
    }
}
