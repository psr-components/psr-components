<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

/**
 * @internal
 * @psalm-import-type Entry from Store
 */
final class FileFormat
{
    private const string ENTRY = "PSRC\x01";

    private const string COUNTER = "PSRN\x01";

    private const int HEADER = 25;

    /**
     * @param Entry $entry
     */
    public static function encode(array $entry, string $key): string
    {
        $expiresAt = $entry[2] ?? null;
        $tags = $entry[4] ?? [];
        $bytes = self::ENTRY . pack('qeV', $expiresAt === null ? 0 : (int) round($expiresAt * 1_000_000.0), $entry[3] ?? 0.0, count($tags));

        foreach ($tags as $tag => $version) {
            $tag = (string) $tag;
            $bytes .= pack('V', strlen($tag)) . $tag . pack('q', $version);
        }

        $bytes .= pack('V', strlen($key)) . $key;

        return $bytes . (($entry[1] ?? false) && is_string($entry[0]) ? $entry[0] : serialize($entry[0]));
    }

    public static function counter(int $value): string
    {
        return self::COUNTER . pack('q', $value);
    }

    /**
     * @return Entry|int|null
     */
    public static function decode(string $bytes, ?string $key = null): array|int|null
    {
        $magic = substr($bytes, 0, 5);

        if ($magic === self::COUNTER) {
            return strlen($bytes) === 13 ? self::int64($bytes, 5) : null;
        }

        $expiry = $magic === self::ENTRY ? self::int64($bytes, 5) : null;
        $delta = strlen($bytes) >= self::HEADER ? unpack('e', $bytes, 13) : false;
        $count = self::uint32($bytes, 21);

        if ($expiry === null || $count === null || !is_float($delta[1] ?? null)) {
            return null;
        }

        $offset = self::HEADER;
        $tags = [];

        for ($index = 0; $index < $count; ++$index) {
            $length = self::uint32($bytes, $offset) ?? -1;
            $tag = substr($bytes, $offset + 4, max(0, $length));
            $version = self::int64($bytes, $offset + 4 + $length);

            if ($version === null || $length < 0 || strlen($tag) !== $length) {
                return null;
            }

            $tags[$tag] = $version;
            $offset += 12 + $length;
        }

        $length = self::uint32($bytes, $offset) ?? -1;
        $stored = substr($bytes, $offset + 4, max(0, $length));

        if ($length < 0 || strlen($stored) !== $length || ($key !== null && $stored !== $key)) {
            return null;
        }

        $payload = substr($bytes, $offset + 4 + $length);

        return $payload === '' ? null : [$payload, true, $expiry === 0 ? null : (float) $expiry / 1_000_000.0, $delta[1], $tags];
    }

    public static function expiry(string $bytes): ?float
    {
        $expiry = substr($bytes, 0, 5) === self::ENTRY ? self::int64($bytes, 5) : null;

        return $expiry === null || $expiry === 0 ? null : $expiry / 1_000_000;
    }

    private static function int64(string $bytes, int $offset): ?int
    {
        $value = strlen($bytes) >= $offset + 8 ? unpack('q', $bytes, $offset) : false;

        return is_int($value[1] ?? null) ? $value[1] : null;
    }

    private static function uint32(string $bytes, int $offset): ?int
    {
        $value = strlen($bytes) >= $offset + 4 ? unpack('V', $bytes, $offset) : false;

        return is_int($value[1] ?? null) ? $value[1] : null;
    }
}
