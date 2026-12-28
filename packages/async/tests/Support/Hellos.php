<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

final class Hellos
{
    /** @param list<string> $protocols */
    public static function record(?string $name, array $protocols = [], int $padding = 0): string
    {
        $extensions = '';

        if ($name !== null) {
            $entry = "\0" . pack('n', strlen($name)) . $name;
            $extensions .= self::extension(0, pack('n', strlen($entry)) . $entry);
        }

        if ($protocols !== []) {
            $list = implode('', array_map(static fn(string $protocol): string => chr(strlen($protocol)) . $protocol, $protocols));
            $extensions .= self::extension(16, pack('n', strlen($list)) . $list);
        }

        if ($padding > 0) {
            $extensions .= self::extension(21, str_repeat("\0", $padding));
        }

        $body = "\x03\x03" . str_repeat("\x2a", 32) . "\x00" . "\x00\x04\x13\x01\xc0\x2b" . "\x01\x00" . ($extensions === '' ? '' : pack('n', strlen($extensions)) . $extensions);
        $handshake = "\x01" . substr(pack('N', strlen($body)), 1) . $body;

        return implode('', array_map(static fn(string $fragment): string => "\x16\x03\x01" . pack('n', strlen($fragment)) . $fragment, str_split($handshake, 16_384)));
    }

    private static function extension(int $type, string $data): string
    {
        return pack('nn', $type, strlen($data)) . $data;
    }
}
