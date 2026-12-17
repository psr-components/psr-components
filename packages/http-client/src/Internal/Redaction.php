<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Psr\Http\Message\UriInterface;

final class Redaction
{
    private const string HIDDEN = '[redacted]';

    private const int LONG = 8;

    private const string BEFORE = '(?<![^\\s?&;(\\[{"\'])';

    private const string AFTER = '(?=[\\s&#)\\]}"\']|$)';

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
        $userInfo = $uri->getUserInfo();

        if ($userInfo !== '') {
            $text = str_replace(array_map(static fn(string $form): string => $form . '@', self::forms($userInfo)), '', $text);
            $colon = strpos($userInfo, ':');
            $text = $colon === false ? $text : self::words($text, substr($userInfo, $colon + 1));
        }

        $query = $uri->getQuery();

        if ($query === '') {
            return $text;
        }

        $text = self::replace($text, '(?:' . implode('|', array_map(static fn(string $form): string => preg_quote($form, '/'), self::forms($query))) . ')' . self::AFTER, self::query($query));

        foreach (explode('&', $query) as $piece) {
            $equals = strpos($piece, '=');

            if ($equals === false) {
                continue;
            }

            $value = substr($piece, $equals + 1);
            $text = self::values(self::pairs($text, substr($piece, 0, $equals), $value), $value);
        }

        return $text;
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

    private static function pairs(string $text, string $name, string $value): string
    {
        if ($name === '') {
            return $text;
        }

        foreach (self::forms($name) as $form) {
            $prefix = self::BEFORE . preg_quote($form, '/') . '=';

            if ($value !== '') {
                $text = self::replace($text, $prefix . '(?:' . implode('|', array_map(static fn(string $raw): string => preg_quote($raw, '/'), self::forms($value))) . ')' . self::AFTER, $form . '=' . self::HIDDEN);
            }

            $text = self::replace($text, $prefix . '(?:' . preg_quote(self::HIDDEN, '/') . self::AFTER . '|[^\s&#)\]}"\']*)', $form . '=' . self::HIDDEN);
        }

        return $text;
    }

    private static function values(string $text, string $value): string
    {
        return strlen($value) < self::LONG ? $text : str_replace(self::forms($value), self::HIDDEN, $text);
    }

    private static function words(string $text, string $secret): string
    {
        if (strlen($secret) >= self::LONG) {
            return self::values($text, $secret);
        }

        foreach ($secret === '' ? [] : self::forms($secret) as $form) {
            $text = self::replace($text, '(?<![\w%])' . preg_quote($form, '/') . '(?![\w%])', self::HIDDEN);
        }

        return $text;
    }

    private static function replace(string $text, string $pattern, string $with): string
    {
        return preg_replace_callback('/' . $pattern . '/', static fn(): string => $with, $text) ?? $text;
    }

    /** @return list<string> */
    private static function forms(string $value): array
    {
        return array_values(array_unique([$value, rawurldecode($value), urldecode($value)]));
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
