<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

/** @internal */
final readonly class ClientHello
{
    public const int LONGEST = 16_389;

    public const int PATIENCE = 1_000_000_000;

    private const int HEADER = 5;

    private const int HANDSHAKE = 22;

    private const int CLIENT_HELLO = 1;

    private const int SERVER_NAME = 0;

    private const int ALPN = 16;

    /** @param list<string> $protocols */
    private function __construct(public ?string $name, public array $protocols) {}

    public static function span(string $bytes): ?int
    {
        $length = strlen($bytes);

        if (($length > 0 && ord($bytes[0]) !== self::HANDSHAKE) || ($length > 1 && ord($bytes[1]) !== 3)) {
            return null;
        }

        if ($length < self::HEADER) {
            return self::HEADER;
        }

        $body = (ord($bytes[3]) << 8) | ord($bytes[4]);

        return $body === 0 || $body > self::LONGEST - self::HEADER ? null : self::HEADER + $body;
    }

    public static function read(string $record): ?self
    {
        if (self::span($record) !== strlen($record) || strlen($record) < self::HEADER + 4 || ord($record[5]) !== self::CLIENT_HELLO) {
            return null;
        }

        $end = 9 + self::number($record, 6, 3);

        if ($end > strlen($record)) {
            return null;
        }

        $at = 9 + 2 + 32;

        foreach ([1, 2, 1] as $width) {
            if ($at + $width > $end) {
                return null;
            }

            $at += $width + self::number($record, $at, $width);
        }

        if ($at === $end) {
            return new self(null, []);
        }

        if ($at + 2 > $end || $at + 2 + self::number($record, $at, 2) !== $end) {
            return null;
        }

        $at += 2;
        $name = null;
        $protocols = [];

        while ($at < $end) {
            if ($at + 4 > $end) {
                return null;
            }

            $type = self::number($record, $at, 2);
            $close = $at + 4 + self::number($record, $at + 2, 2);
            $at += 4;

            if ($close > $end) {
                return null;
            }

            if ($type === self::SERVER_NAME) {
                $names = self::list($record, $at, $close, 2, 3);

                if ($names === null) {
                    return null;
                }

                foreach ($names as $entry) {
                    if ($entry[0] === "\0") {
                        $host = substr($entry, 3);
                        $name = preg_match('/\A[A-Za-z0-9._-]{1,253}\z/', $host) === 1 ? strtolower($host) : null;

                        break;
                    }
                }
            } elseif ($type === self::ALPN) {
                $offered = self::list($record, $at, $close, 1, 1);

                if ($offered === null) {
                    return null;
                }

                foreach ($offered as $protocol) {
                    $protocols[] = substr($protocol, 1);
                }
            }

            $at = $close;
        }

        return new self($name, $protocols);
    }

    /** @return list<string>|null */
    private static function list(string $record, int $at, int $close, int $prefix, int $lead): ?array
    {
        if ($at + 2 > $close || $at + 2 + self::number($record, $at, 2) !== $close) {
            return null;
        }

        $at += 2;
        $entries = [];

        while ($at < $close) {
            if ($at + $lead > $close) {
                return null;
            }

            $length = self::number($record, $at + $lead - $prefix, $prefix);
            $next = $at + $lead + $length;

            if ($length === 0 || $next > $close) {
                return null;
            }

            $entries[] = substr($record, $at, $next - $at);
            $at = $next;
        }

        return $entries === [] ? null : $entries;
    }

    private static function number(string $bytes, int $at, int $width): int
    {
        $value = 0;

        for ($i = 0; $i < $width; ++$i) {
            $value = ($value << 8) | ord($bytes[$at + $i]);
        }

        return $value;
    }
}
