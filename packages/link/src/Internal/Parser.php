<?php

declare(strict_types=1);

namespace PsrComponents\Link\Internal;

use PsrComponents\Link\Link;

/**
 * @internal
 */
final class Parser
{
    private const string LINKS = '/(*NO_START_OPT)\\G[ \\t,]*+<((?:[A-Za-z0-9\\-._~:\\/?#\\[\\]@!$&\'()*+,;=]++|%[0-9A-Fa-f]{2})*+)>(?:[ \\t]*+;[ \\t]*+(?i:rel)[ \\t]*+=[ \\t]*+("[^"\\\\]*+"|[^ \\t;,"]++)[ \\t]*+(?:,|$)|((?:[ \\t]*+;[ \\t]*+(?:[!#$%&\'*+\\-.^_`|~0-9A-Za-z]++(?:[ \\t]*+=[ \\t]*+(?:"(?:[^"\\\\]++|\\\\.)*+"|[^ \\t;,"][^ \\t;,]*+)?+)?+)?+)*+)[ \\t]*+(?:,|$))/sD';






    /**
     * @return list<Link>
     */
    public static function parse(string $header, ?string $base, bool $fast = true): array
    {
        $links = [];
        $length = \strlen($header);
        $at = 0;
        $literal = false;

        while ($at < $length) {
            $matches = [];
            $count = $fast && !$literal ? preg_match_all(self::LINKS, $header, $matches, PREG_SET_ORDER, $at) : 0;

            if ($count === false) {
                $fast = false;
            } elseif ($count > 0) {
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

            if (!self::scan($header, $at, $length, $base, $links, $literal)) {
                break;
            }
        }

        return $links;
    }

    /**
     * @param list<Link> $links
     */
    private static function scan(string $header, int &$at, int $length, ?string $base, array &$links, bool &$literal): bool
    {
        $at += strspn($header, " \t,", $at);

        if ($at >= $length) {
            return true;
        }

        if ($header[$at] !== '<') {
            $at = self::skip($header, $at, $at, $length, $literal);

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
        $found = [];
        $at = self::prefix($header, $close + 1, $length, $found, $literal);
        $at += strspn($header, " \t", $at);

        if ($at < $length && $header[$at] !== ',') {
            $at = self::skip($header, $at, $close + 1, $length, $literal);

            return true;
        }

        $rel = null;
        $params = [];

        foreach ($found as [$name, $value]) {
            self::parameter($name, $value, $rel, $params);
        }

        $link = self::link(Uri::encode($href), $rel, $params, $base);

        if ($link instanceof Link) {
            $links[] = $link;
        }

        return true;
    }

    /**
     * @param list<array{string, string|true}> $found
     */
    private static function prefix(string $header, int $at, int $length, array &$found, bool $literal = false): int
    {
        while (true) {
            $next = $at + strspn($header, " \t", $at);

            if ($next >= $length || $header[$next] !== ';') {
                return $at;
            }

            $next += 1 + strspn($header, " \t", $next + 1);
            $size = strspn($header, Rules::TOKEN, $next);

            if ($size === 0) {
                $at = $next;

                continue;
            }

            $name = substr($header, $next, $size);
            $at = $next + $size;
            $next = $at + strspn($header, " \t", $at);

            if ($next >= $length || $header[$next] !== '=') {
                $found[] = [$name, true];

                continue;
            }

            $next += 1 + strspn($header, " \t", $next + 1);

            if ($next < $length && $header[$next] === '"') {
                $end = self::quoted($header, $next, $length, $literal);

                if ($end === null) {
                    return $next;
                }

                $found[] = [$name, substr($header, $next, $end - $next)];
                $at = $end;

                continue;
            }

            $size = strcspn($header, " \t;,", $next);
            $found[] = [$name, substr($header, $next, $size)];
            $at = $next + $size;
        }
    }

    private static function quoted(string $header, int $at, int $length, bool $literal = false): ?int
    {
        ++$at;

        while ($at < $length) {
            $at += strcspn($header, $literal ? '"\\,' : '"\\', $at);

            if ($at >= $length || $header[$at] === ',') {
                return null;
            }

            if ($header[$at] === '"') {
                return $at + 1;
            }

            $at += 2;
        }

        return null;
    }

    /**
     * @param array<array-key, list<string|true|array{string|true}>> $params
     */
    private static function params(string $text, string|true|null &$rel, array &$params): void
    {
        if (stripos($text, 'rel') === false) {
            return;
        }

        $found = [];
        self::prefix($text, 0, \strlen($text), $found);

        foreach ($found as [$name, $value]) {
            self::parameter($name, $value, $rel, $params);
        }
    }

    /**
     * @param array<array-key, list<string|true|array{string|true}>> $params
     */
    private static function parameter(string $name, string|true $value, string|true|null &$rel, array &$params): void
    {
        if (\is_string($value) && str_starts_with($value, '"')) {
            $value = substr($value, 1, -1);

            if (str_contains($value, '\\')) {
                $value = (string) preg_replace('/\\\\(.)/s', '$1', $value);
            }
        }

        $name = strtolower($name);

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

    private static function skip(string $header, int $at, int $resync, int $length, bool &$literal): int
    {
        while (!$literal) {
            $at += strcspn($header, ',"', $at);

            if ($at >= $length) {
                return $length;
            }

            if ($header[$at] === ',') {
                return $at + 1;
            }

            $end = self::quoted($header, $at, $length);

            if ($end === null) {
                $literal = true;
            } else {
                $at = $end;
            }
        }

        while (($comma = strpos($header, ',', $resync)) !== false) {
            $resync = $comma + 1;
            $next = $resync + strspn($header, " \t", $resync);

            if ($next < $length && $header[$next] === '<') {
                return $resync;
            }
        }

        return $length;
    }
}
