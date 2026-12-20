<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Psr\Http\Message\UriInterface;

/**
 * @internal
 */
final class Redaction
{
    private const string HIDDEN = '[redacted]';

    private const array NAMES = ['authorization', 'proxy-authorization', 'cookie', 'set-cookie', 'cookie2', 'set-cookie2'];

    private const array WORDS = ['key', 'token', 'secret', 'auth', 'session', 'pass', 'pwd', 'signature', 'credential', 'jwt', 'bearer', 'csrf'];

    public static function uri(UriInterface $uri): string
    {
        $bare = (string) $uri->withUserInfo('')->withFragment('')->withQuery('');
        $query = $uri->getQuery();

        return $query === '' ? $bare : $bare . '?' . self::query($query);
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

    public static function sensitive(string $name): bool
    {
        $name = strtolower($name);

        return in_array($name, self::NAMES, true) || array_any(self::WORDS, static fn(string $word): bool => str_contains($name, $word));
    }

    private static function query(string $query): string
    {
        return implode('&', array_map(static function (string $piece): string {
            $equals = strpos($piece, '=');

            if ($equals === false) {
                return $piece === '' ? '' : self::HIDDEN;
            }

            return substr($piece, 0, $equals) . '=' . self::HIDDEN;
        }, explode('&', $query)));
    }

    /** @param list<string> $listed */
    private static function hidden(string $name, array $listed): bool
    {
        return in_array($name, $listed, true) || self::sensitive($name);
    }
}
