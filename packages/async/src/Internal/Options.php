<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use PsrComponents\Async\Exceptions\InvalidOption;

/** @internal */
final class Options
{
    public const int LONGEST = 9_223_372_036;

    public static function nanoseconds(string $option, float|int $seconds): int
    {
        if (is_int($seconds)) {
            if ($seconds >= 0 && $seconds <= self::LONGEST) {
                return $seconds * 1_000_000_000;
            }
        } elseif ($seconds >= 0.0 && $seconds <= (float) self::LONGEST) {
            return (int) round($seconds * 1_000_000_000.0);
        }

        throw new InvalidOption($option, sprintf('must be a finite number of seconds from 0 to %d, not %s', self::LONGEST, var_export($seconds, true)));
    }

    /**
     * @param array<mixed> $alpn
     * @return list<string>
     */
    public static function protocols(array $alpn): array
    {
        $protocols = [];

        foreach ($alpn as $protocol) {
            if (!is_string($protocol) || preg_match('/\A[^,\x00]{1,255}\z/', $protocol) !== 1) {
                throw new InvalidOption('alpn', sprintf('takes protocol names of 1 to 255 bytes with no comma or NUL byte, such as h2 or http/1.1, not %s', is_string($protocol) ? sprintf("'%s'", Quote::bytes($protocol)) : var_export($protocol, true)));
            }

            $protocols[] = $protocol;
        }

        return $protocols;
    }

    public static function limit(?int $limit): void
    {
        if ($limit !== null && $limit < 1) {
            throw new InvalidOption('limit', sprintf('must be at least 1, not %d; pass null to start every item at once', $limit));
        }
    }
}
