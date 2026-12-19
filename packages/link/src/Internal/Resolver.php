<?php

declare(strict_types=1);

namespace PsrComponents\Link\Internal;

use PsrComponents\Link\Exceptions\InvalidBaseUri;

/**
 * @internal
 */
final class Resolver
{
    public static function base(string $base): string
    {
        $encoded = Uri::encode($base);

        if (preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:/', $encoded) !== 1) {
            throw new InvalidBaseUri($base);
        }

        return $encoded;
    }

    public static function resolve(string $reference, string $base): string
    {
        [$scheme, $authority, $path, $query, $fragment] = self::split($reference);

        if ($scheme !== null) {
            $path = self::dots($path);
        } else {
            [$scheme, $baseAuthority, $basePath, $baseQuery] = self::split($base);

            if ($authority !== null) {
                $path = self::dots($path);
            } elseif ($path === '') {
                $authority = $baseAuthority;
                $path = $basePath;
                $query ??= $baseQuery;
            } else {
                $authority = $baseAuthority;
                $path = self::dots($path[0] === '/' ? $path : self::merge($baseAuthority, $basePath, $path));
            }
        }

        return ($scheme === null ? '' : $scheme . ':')
            . ($authority === null ? '' : '//' . $authority)
            . $path
            . ($query === null ? '' : '?' . $query)
            . ($fragment === null ? '' : '#' . $fragment);
    }

    /**
     * @return array{?string, ?string, string, ?string, ?string}
     */
    private static function split(string $uri): array
    {
        preg_match('~^(?:([^:/?#]+):)?(?://([^/?#]*))?([^?#]*)(?:\?([^#]*))?(?:#(.*))?$~sD', $uri, $match, PREG_UNMATCHED_AS_NULL);

        return [$match[1] ?? null, $match[2] ?? null, $match[3] ?? '', $match[4] ?? null, $match[5] ?? null];
    }

    private static function merge(?string $authority, string $basePath, string $path): string
    {
        if ($authority !== null && $basePath === '') {
            return '/' . $path;
        }

        $slash = strrpos($basePath, '/');

        return ($slash === false ? '' : substr($basePath, 0, $slash + 1)) . $path;
    }

    private static function dots(string $path): string
    {
        if (!str_contains($path, '.')) {
            return $path;
        }

        $kept = [];
        $segments = explode('/', $path);
        $last = $segments[\count($segments) - 1];

        foreach ($segments as $segment) {
            if ($segment === '..') {
                array_pop($kept);
            } elseif ($segment !== '.') {
                $kept[] = $segment;
            }
        }

        $result = implode('/', $kept);

        if ($path[0] === '/' && !str_starts_with($result, '/')) {
            return '/' . $result;
        }

        return $result !== '' && ($last === '.' || $last === '..') ? $result . '/' : $result;
    }
}
