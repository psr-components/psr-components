<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Psr\Http\Message\UriInterface;

final class Redaction
{
    private const string HIDDEN = '[redacted]';

    private const array NAMES = ['authorization', 'proxy-authorization', 'cookie', 'set-cookie'];

    private const array WORDS = ['key', 'token', 'secret', 'auth', 'session', 'password', 'signature'];

    public static function uri(UriInterface $uri): string
    {
        $bare = (string) $uri->withUserInfo('')->withFragment('')->withQuery('');
        $query = $uri->getQuery();

        return $query === '' ? $bare : $bare . '?' . self::query($query);
    }

    public static function text(string $text, UriInterface $uri): string
    {
        $query = $uri->getQuery();

        if ($query !== '') {
            $text = str_replace([$query, rawurldecode($query)], self::query($query), $text);
        }

        $userInfo = $uri->getUserInfo();

        return $userInfo === '' ? $text : str_replace([$userInfo . '@', rawurldecode($userInfo) . '@'], '', $text);
    }

    /**
     * @param array<array-key, array<string>> $headers
     * @param list<string> $redact
     * @return array<array-key, string>
     */
    public static function headers(array $headers, array $redact): array
    {
        $listed = array_map(strtolower(...), $redact);
        $shown = [];

        foreach ($headers as $name => $values) {
            $shown[$name] = self::hidden(strtolower((string) $name), $listed) ? self::HIDDEN : implode(', ', $values);
        }

        return $shown;
    }

    private static function query(string $query): string
    {
        return implode('&', array_map(static function (string $piece): string {
            $equals = strpos($piece, '=');

            return $equals === false ? $piece : substr($piece, 0, $equals) . '=' . self::HIDDEN;
        }, explode('&', $query)));
    }

    /** @param list<string> $listed */
    private static function hidden(string $name, array $listed): bool
    {
        if (in_array($name, self::NAMES, true) || in_array($name, $listed, true)) {
            return true;
        }

        return array_any(self::WORDS, static fn(string $word): bool => str_contains($name, $word));
    }
}
