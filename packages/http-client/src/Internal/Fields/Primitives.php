<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Fields;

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
            throw self::cut('an integer');
        }

        $max = (1 << $prefixBits) - 1;
        $value = ord($block[$offset++]) & $max;

        if ($value < $max) {
            return $value;
        }

        for ($shift = 0; ; $shift += 7) {
            if ($offset >= strlen($block)) {
                throw self::cut('an integer');
            }

            if ($shift > 28) {
                throw new EncodingError('an integer is encoded in too many bytes');
            }

            $byte = ord($block[$offset++]);
            $value += ($byte & 0x7f) << $shift;

            if ($value > self::MAX_INTEGER) {
                throw new EncodingError('an integer is larger than 2^31 - 1');
            }

            if (($byte & 0x80) === 0) {
                return $value;
            }
        }
    }

    public static function string(string $value, int $prefixBits = 7, int $flags = 0): string
    {
        $coded = Huffman::length($value);

        if ($coded < strlen($value)) {
            return self::integer($coded, $prefixBits, $flags | (1 << $prefixBits)) . Huffman::encode($value);
        }

        return self::integer(strlen($value), $prefixBits, $flags) . $value;
    }

    public static function readString(string $block, int &$offset, int $maxLength, int $prefixBits = 7): string
    {
        $huffman = $offset < strlen($block) && (ord($block[$offset]) & (1 << $prefixBits)) !== 0;
        $length = self::readInteger($block, $offset, $prefixBits);

        if ($length > strlen($block) - $offset) {
            throw self::cut('a string');
        }

        $raw = substr($block, $offset, $length);
        $offset += $length;

        if ($huffman) {
            return Huffman::decode($raw, $maxLength);
        }

        if ($length > $maxLength) {
            throw new EncodingError(sprintf('a string is longer than %d bytes', $maxLength), true);
        }

        return $raw;
    }

    private static function cut(string $what): EncodingError
    {
        return new EncodingError($what . ' is cut short');
    }
}
