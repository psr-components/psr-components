<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3\Qpack;

use PsrComponents\Http\Client\Internal\Fields\EncodingError;
use PsrComponents\Http\Client\Internal\Fields\Primitives;
use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Http3\ProtocolError;

/**
 * @internal
 */
final readonly class Decoder
{
    public const int MAX_SIZE = 65_536;

    public const int MAX_LINES = 200;

    public function __construct(public int $maxSize = self::MAX_SIZE, public int $maxLines = self::MAX_LINES) {}

    /** @return list<array{string, string}>|null */
    public function decode(string $section): ?array
    {
        try {
            return $this->fields($section);
        } catch (EncodingError $error) {
            return $error->tooLong ? null : throw new ProtocolError(ErrorCode::QpackDecompressionFailed, $error->of('the QPACK field section'));
        }
    }

    /** @return list<array{string, string}>|null */
    private function fields(string $section): ?array
    {
        $offset = 0;

        if (Primitives::readInteger($section, $offset, 8) !== 0) {
            throw self::failure('has a Required Insert Count above 0, but this client keeps no dynamic table');
        }

        if (isset($section[$offset]) && $section[$offset] >= "\x80") {
            throw self::failure('has a negative Base: its Sign bit is set with a Required Insert Count of 0');
        }

        Primitives::readInteger($section, $offset, 7);

        $fields = [];
        $size = 0;
        $length = strlen($section);

        while ($offset < $length) {
            $field = $this->line($section, $offset);
            $size += strlen($field[0]) + strlen($field[1]) + 32;

            if ($size > $this->maxSize || count($fields) >= $this->maxLines) {
                return null;
            }

            $fields[] = $field;
        }

        return $fields;
    }

    /** @return array{string, string} */
    private function line(string $section, int &$offset): array
    {
        $byte = ord($section[$offset]);

        if (($byte & 0x80) !== 0) {
            return self::entry(self::staticIndex($byte & 0x40, Primitives::readInteger($section, $offset, 6)));
        }

        if (($byte & 0x40) !== 0) {
            $name = self::entry(self::staticIndex($byte & 0x10, Primitives::readInteger($section, $offset, 4)))[0];

            return [$name, Primitives::readString($section, $offset, $this->maxSize)];
        }

        if (($byte & 0x20) !== 0) {
            $name = Primitives::readString($section, $offset, $this->maxSize, 3);

            return [$name, Primitives::readString($section, $offset, $this->maxSize)];
        }

        throw self::failure('has a post-base reference, but this client keeps no dynamic table');
    }

    private static function staticIndex(int $static, int $index): int
    {
        if ($static === 0) {
            throw self::failure('refers to the dynamic table, which this client keeps empty');
        }

        return $index;
    }

    /** @return array{string, string} */
    private static function entry(int $index): array
    {
        return StaticTable::ENTRIES[$index] ?? throw self::failure(sprintf('refers to static table index %d, past its %d entries', $index, count(StaticTable::ENTRIES)));
    }

    private static function failure(string $fragment): ProtocolError
    {
        return new ProtocolError(ErrorCode::QpackDecompressionFailed, 'the QPACK field section ' . $fragment);
    }
}
