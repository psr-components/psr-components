<?php

declare(strict_types=1);

namespace PsrComponents\Link\Internal;

use PsrComponents\Link\Link;

/**
 * @internal
 */
final class Parser
{
    private const string LINKS = '/\\G[ \\t,]*+<((?:[A-Za-z0-9\\-._~:\\/?#\\[\\]@!$&\'()*+,;=]++|%[0-9A-Fa-f]{2})*+)>(?:[ \\t]*+;[ \\t]*+(?i:rel)[ \\t]*+=[ \\t]*+("[^"\\\\]*+"|[^ \\t;,"]++)[ \\t]*+(?:,|$)|((?:[ \\t]*+;[ \\t]*+(?:[!#$%&\'*+\\-.^_`|~0-9A-Za-z]++(?:[ \\t]*+=[ \\t]*+(?:"(?:[^"\\\\]++|\\\\.)*+"|[^ \\t;,"][^ \\t;,]*+)?+)?+)?+)*+)[ \\t]*+(?:,|$))/sD';

    private const string PARAMS = '/;[ \\t]*+([!#$%&\'*+\\-.^_`|~0-9A-Za-z]++)(?:[ \\t]*+=[ \\t]*+("(?:[^"\\\\]++|\\\\.)*+"|[^ \\t;,]*+))?/s';

    private const string PREFIX = '/\\G(?:[ \\t]*+;[ \\t]*+(?:[!#$%&\'*+\\-.^_`|~0-9A-Za-z]++(?:[ \\t]*+=[ \\t]*+(?:"(?:[^"\\\\]++|\\\\.)*+"|[^ \\t;,"][^ \\t;,]*+)?+)?+)?+)*+/s';

    /**
     * @return list<Link>
     */
    public static function parse(string $header, ?string $base, bool $fast = true): array
    {
        $links = [];
        $length = \strlen($header);
        $at = 0;

        while ($at < $length) {
            if ($fast && preg_match_all(self::LINKS, $header, $matches, PREG_SET_ORDER, $at) > 0) {
                foreach ($matches as $match) {
                    $at += \strlen($match[0]);
                    $rel = $match[2] ?? '';
                    $params = [];

                    if ($rel === '') {
                        $rel = null;
                        self::params($match[3] ?? '', $rel, $params);
                    } elseif ($rel[0] === '"') {
                        $rel = substr($rel, 1, -1);
                    }

                    $link = self::link($match[1], $rel, $params, $base);

                    if ($link instanceof \PsrComponents\Link\Link) {
                        $links[] = $link;
                    }
                }

                continue;
            }

            if (!self::scan($header, $at, $length, $base, $links)) {
                break;
            }
        }

        return $links;
    }

    /**
     * @param list<Link> $links
     */
    private static function scan(string $header, int &$at, int $length, ?string $base, array &$links): bool
    {
        $at += strspn($header, " \t,", $at);

        if ($at >= $length) {
            return true;
        }

        if ($header[$at] !== '<') {
            $at = self::skip($header, $at, $length);

            return true;
        }

        $close = strpos($header, '>', $at + 1);

        if ($close === false) {
            return false;
        }

        $open = (int) strrpos($header, '<', $close - $length);

        if ($open > $at) {
            $at = $open;

            return true;
        }

        $href = substr($header, $at + 1, $close - $at - 1);
        preg_match(self::PREFIX, $header, $prefix, 0, $close + 1);
        $text = $prefix[0] ?? '';
        $at = $close + 1 + \strlen($text);
        $at += strspn($header, " \t", $at);

        if ($at < $length && $header[$at] !== ',') {
            $at = self::skip($header, $at, $length);

            return true;
        }

        $rel = null;
        $params = [];
        self::params($text, $rel, $params);
        $link = self::link(Uri::encode($href), $rel, $params, $base);

        if ($link instanceof \PsrComponents\Link\Link) {
            $links[] = $link;
        }

        return true;
    }

    /**
     * @param array<array-key, list<string|true|array{string|true}>> $params
     */
    private static function params(string $text, string|true|null &$rel, array &$params): void
    {
        if (stripos($text, 'rel') === false) {
            return;
        }

        preg_match_all(self::PARAMS, $text, $found, PREG_SET_ORDER);

        foreach ($found as $param) {
            $value = $param[2] ?? true;

            if (\is_string($value) && str_starts_with($value, '"')) {
                $value = substr($value, 1, -1);

                if (str_contains($value, '\\')) {
                    $value = (string) preg_replace('/\\\\(.)/s', '$1', $value);
                }
            }

            self::collect(strtolower($param[1]), $value, $rel, $params);
        }
    }

    /**
     * @param array<array-key, list<string|true|array{string|true}>> $params
     */
    private static function collect(string $name, string|true $value, string|true|null &$rel, array &$params): void
    {
        if ($name === 'rel') {
            $rel ??= $value;
        } elseif (str_ends_with($name, '*')) {
            $params[substr($name, 0, -1)][] = [$value];
        } else {
            $params[$name][] = $value;
        }
    }

    /**
     * @param array<array-key, list<string|true|array{string|true}>> $params
     */
    private static function link(string $href, string|true|null $rel, array $params, ?string $base): ?Link
    {
        if (!\is_string($rel)) {
            return null;
        }

        if (isset(Rules::$rels[$rel])) {
            $rels = [Rules::$rels[$rel]];
        } else {
            $rels = [];

            foreach (explode(' ', strtr($rel, "\t\r\n", '   ')) as $one) {
                if (Rules::isRel($one)) {
                    $rels[] = $one;
                }
            }

            if ($rels === []) {
                return null;
            }
        }

        $attributes = [];

        foreach ($params as $name => $entries) {
            $name = (string) $name;
            $plain = [];
            $extended = [];
            $decoded = false;

            foreach ($entries as $entry) {
                if ($entry === true) {
                    $plain[] = true;
                    $extended[] = true;
                } elseif (\is_string($entry)) {
                    if (Rules::isText($entry)) {
                        $plain[] = $entry;
                    }
                } elseif (\is_string($entry[0]) && ($text = self::decode($entry[0])) !== null) {
                    $extended[] = $text;
                    $decoded = true;
                }
            }

            $kept = $decoded ? $extended : $plain;

            if ($kept !== [] && Rules::isName($name)) {
                $attributes[$name] = \count($kept) === 1 ? $kept[0] : $kept;
            }
        }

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

    private static function skip(string $header, int $at, int $length): int
    {
        preg_match('/\\G(?:[^,"]++|"(?:[^"\\\\]++|\\\\.)*+")*+/s', $header, $match, 0, $at);
        $at += \strlen($match[0] ?? '');

        return $at < $length && $header[$at] === ',' ? $at + 1 : $length;
    }
}
