<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http1;

/**
 * @internal
 */
final class ResponseParser
{
    public const int MAX_HEAD = 65_536;

    public const int MAX_FIELDS = 200;

    private const string BARE = '/\r(?!\n)|(?<!\r)\n/';

    public static function head(string &$buffer): ?ResponseHead
    {
        $end = strpos($buffer, "\r\n\r\n");

        if ($end === false) {
            $scanned = str_ends_with($buffer, "\r") ? substr($buffer, 0, -1) : $buffer;

            if (preg_match(self::BARE, $scanned) === 1) {
                throw new Malformed('a line in the response head contains a bare CR or LF');
            }

            if (strlen($buffer) > self::MAX_HEAD) {
                throw new Malformed(sprintf('the response head is larger than %d bytes', self::MAX_HEAD));
            }

            if (substr_count($buffer, "\r\n") > self::MAX_FIELDS + 1) {
                throw new Malformed(sprintf('the response has more than %d header fields', self::MAX_FIELDS));
            }

            return null;
        }

        if ($end + 4 > self::MAX_HEAD) {
            throw new Malformed(sprintf('the response head is larger than %d bytes', self::MAX_HEAD));
        }

        $lines = explode("\r\n", substr($buffer, 0, $end));

        if (preg_match(self::BARE, substr($buffer, 0, $end)) === 1) {
            throw new Malformed('a line in the response head contains a bare CR or LF');
        }

        if (count($lines) - 1 > self::MAX_FIELDS) {
            throw new Malformed(sprintf('the response has more than %d header fields', self::MAX_FIELDS));
        }

        $buffer = substr($buffer, $end + 4);
        $status = array_shift($lines);

        if (preg_match('/^HTTP\/1\.([01]) (\d{3})(?: ([^\x00-\x08\x0a-\x1f\x7f]*))?$/D', $status, $match) !== 1) {
            throw new Malformed(sprintf('the status line "%s" is not HTTP/1.x', self::clip($status)));
        }

        $code = (int) $match[2];

        if ($code < 100 || $code > 599) {
            throw new Malformed(sprintf('the status code %d is outside 100 to 599', $code));
        }

        $headers = [];
        $names = [];

        foreach ($lines as $line) {
            [$field, $value] = self::field($line, 'header');
            $name = $names[strtolower($field)] ??= $field;
            $headers[$name][] = $value;
        }

        return new ResponseHead($code, $match[3] ?? '', '1.' . $match[1], $headers, $names);
    }

    /** @return array{string, string} */
    public static function field(string $line, string $kind): array
    {
        if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t")) {
            throw new Malformed(sprintf('the response folds a %s over two lines, which HTTP/1.1 forbids', $kind));
        }

        if (preg_match('/^([!#$%&\'*+\-.^_`|~0-9A-Za-z]+):(.*)$/sD', $line, $field) !== 1) {
            throw new Malformed(sprintf('the %s line "%s" is not a valid field', $kind, self::clip($line)));
        }

        $value = trim($field[2], " \t");

        if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value) === 1) {
            throw new Malformed(sprintf('the %s %s contains a control character', $kind, $field[1]));
        }

        return [$field[1], $value];
    }

    private static function clip(string $line): string
    {
        return strlen($line) > 80 ? substr($line, 0, 80) . '...' : $line;
    }
}
