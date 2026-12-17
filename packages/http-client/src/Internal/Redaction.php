<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Psr\Http\Message\UriInterface;

final class Redaction
{
    private const string HIDDEN = '[redacted]';

    private const int LONG = 8;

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
            $text = str_replace([$userInfo . '@', rawurldecode($userInfo) . '@'], '', $text);
            $password = strpos($userInfo, ':');
            $text = $password === false ? $text : self::values($text, substr($userInfo, $password + 1));
        }

        foreach (explode('&', $uri->getQuery()) as $piece) {
            $equals = strpos($piece, '=');

            if ($equals === false || $equals === 0) {
                continue;
            }

            $text = self::values(self::pairs($text, substr($piece, 0, $equals)), substr($piece, $equals + 1));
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

    private static function pairs(string $text, string $name): string
    {
        foreach (array_unique([$name, rawurldecode($name), urldecode($name)]) as $form) {
            $text = preg_replace_callback(
                '/(?<![^\s?&;(\[{"\'])' . preg_quote($form, '/') . '=[^\s&#)\]}"\']*/',
                static fn(): string => $form . '=' . self::HIDDEN,
                $text,
            ) ?? $text;
        }

        return $text;
    }

    private static function values(string $text, string $value): string
    {
        if (strlen($value) < self::LONG) {
            return $text;
        }

        return str_replace(array_unique([$value, rawurldecode($value), urldecode($value)]), self::HIDDEN, $text);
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
