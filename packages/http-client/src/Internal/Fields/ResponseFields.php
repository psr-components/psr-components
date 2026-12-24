<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Fields;

use PsrComponents\Http\Client\Internal\Http1\Malformed;

/**
 * @internal
 */
final class ResponseFields
{
    private const array CONNECTION_SPECIFIC = ['connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'upgrade'];

    /**
     * @param list<array{string, string}> $fields
     * @return array{int, list<array{string, string}>}
     */
    public static function check(array $fields): array
    {
        $status = null;
        $regular = false;
        $headers = [];

        foreach ($fields as [$name, $value]) {
            if (!str_starts_with($name, ':')) {
                $regular = true;
                self::field($name, $value);
                $headers[] = [$name, $value];

                continue;
            }

            if ($regular) {
                throw new Malformed(sprintf('the response has the pseudo-header %s after a regular field', $name));
            }

            if ($name !== ':status') {
                throw new Malformed(sprintf('the response has the pseudo-header %s, which responses may not carry', $name));
            }

            if ($status !== null) {
                throw new Malformed('the response has more than one :status pseudo-header');
            }

            if (preg_match('/^[1-5][0-9]{2}$/D', $value) !== 1) {
                throw new Malformed(sprintf('the response has the invalid status %s', $value));
            }

            $status = (int) $value;
        }

        if ($status === null) {
            throw new Malformed('the response has no :status pseudo-header');
        }

        if ($status === 101) {
            throw new Malformed('the server answered 101, which HTTP/2 and HTTP/3 do not allow');
        }

        return [$status, $headers];
    }

    /** @param list<array{string, string}> $fields */
    public static function trailers(array $fields): void
    {
        foreach ($fields as [$name, $value]) {
            if (str_starts_with($name, ':')) {
                throw new Malformed(sprintf('the response trailers carry the pseudo-header %s', $name));
            }

            self::field($name, $value);
        }
    }

    private static function field(string $name, string $value): void
    {
        if (preg_match('/^[!#$%&\'*+\-.^_`|~0-9a-z]+$/D', $name) !== 1) {
            throw new Malformed(sprintf('the response has the field name "%s", which is not a lower-case token', addcslashes($name, "\0..\37\177")));
        }

        if (in_array($name, self::CONNECTION_SPECIFIC, true)) {
            throw new Malformed(sprintf('the response has the connection-specific field %s, which HTTP/2 and HTTP/3 do not allow', $name));
        }

        if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]|^[ \t]|[ \t]$/D', $value) === 1) {
            throw new Malformed(sprintf('the response field %s has a value with a control character or surrounding whitespace', $name));
        }
    }

    /** @param list<array{string, string}> $headers */
    public static function contentLength(array $headers): ?int
    {
        $values = [];

        foreach ($headers as [$name, $value]) {
            if ($name === 'content-length') {
                $values[] = $value;
            }
        }

        if ($values === []) {
            return null;
        }

        if (count(array_unique($values)) !== 1 || preg_match('/^[0-9]{1,18}$/D', $values[0]) !== 1) {
            throw new Malformed(sprintf('the response has an invalid Content-Length: %s', implode(', ', $values)));
        }

        return (int) $values[0];
    }
}
