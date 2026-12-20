<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http2\Hpack;

use PsrComponents\Http\Client\Internal\Http2\ErrorCode;
use PsrComponents\Http\Client\Internal\Http2\ProtocolError;

/**
 * @internal
 */
final class Primitives
{
    private const int MAX_INTEGER = 0x7fffffff;

    public static function integer(int $value, int $prefixBits, int $flags): string
    {
        $max = (1 << $prefixBits) - 1;

        if ($value < $max) {
            return chr(($flags | $value) & 0xff);
        }

        $out = chr(($flags | $max) & 0xff);
        $value -= $max;

        while ($value >= 128) {
            $out .= chr(($value & 0x7f) | 0x80);
            $value >>= 7;
        }

        return $out . chr($value & 0x7f);
    }

    public static function readInteger(string $block, int &$offset, int $prefixBits): int
    {
        if ($offset >= strlen($block)) {
            throw self::truncated();
        }

        $max = (1 << $prefixBits) - 1;
        $value = ord($block[$offset++]) & $max;

        if ($value < $max) {
            return $value;
        }

        for ($shift = 0; ; $shift += 7) {
            if ($offset >= strlen($block)) {
                throw self::truncated();
            }

            if ($shift > 28) {
                throw new ProtocolError(ErrorCode::CompressionError, 'the HPACK block holds an integer encoded in too many bytes');
            }

            $byte = ord($block[$offset++]);
            $value += ($byte & 0x7f) << $shift;

            if ($value > self::MAX_INTEGER) {
                throw new ProtocolError(ErrorCode::CompressionError, 'the HPACK block holds an integer larger than 2^31 - 1');
            }

            if (($byte & 0x80) === 0) {
                return $value;
            }
        }
    }

    public static function string(string $value): string
    {
        $coded = Huffman::length($value);

        if ($coded < strlen($value)) {
            return self::integer($coded, 7, 0x80) . Huffman::encode($value);
        }

        return self::integer(strlen($value), 7, 0) . $value;
    }

    public static function readString(string $block, int &$offset, int $maxLength): string
    {
        $huffman = $offset < strlen($block) && (ord($block[$offset]) & 0x80) !== 0;
        $length = self::readInteger($block, $offset, 7);

        if ($length > strlen($block) - $offset) {
            throw self::truncated();
        }

        $raw = substr($block, $offset, $length);
        $offset += $length;

        if ($huffman) {
            return Huffman::decode($raw, $maxLength);
        }

        if ($length > $maxLength) {
            throw new ProtocolError(ErrorCode::CompressionError, sprintf('the HPACK block holds a string longer than %d bytes', $maxLength));
        }

        return $raw;
    }

    private static function truncated(): ProtocolError
    {
        return new ProtocolError(ErrorCode::CompressionError, 'the HPACK block ends in the middle of a field');
    }
}
