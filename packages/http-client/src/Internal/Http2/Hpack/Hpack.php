<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http2\Hpack;

use Override;
use PsrComponents\Http\Client\Internal\Fields\EncodingError;
use PsrComponents\Http\Client\Internal\Fields\Primitives;
use PsrComponents\Http\Client\Internal\Http2\ErrorCode;
use PsrComponents\Http\Client\Internal\Http2\ProtocolError;
use PsrComponents\Http\Client\Internal\Redaction;

/**
 * @internal
 */
final class Hpack implements HpackCodec
{
    private const int ENCODER_TABLE_SIZE = 4096;

    private const int REMEMBERED_NAMES = 256;

    private readonly DynamicTable $decoderTable;

    private readonly DynamicTable $encoderTable;

    private int $encoderCapacity = self::ENCODER_TABLE_SIZE;

    private ?int $pendingUpdate = null;

    private ?int $smallestUpdate = null;

    /** @var array<string, bool> */
    private array $sensitive = [];

    /** @param list<string> $credentials */
    public function __construct(private readonly int $decoderTableSize = 4096, private readonly int $maxListSize = 65_536, private readonly array $credentials = [])
    {
        $this->decoderTable = new DynamicTable($decoderTableSize);
        $this->encoderTable = new DynamicTable(self::ENCODER_TABLE_SIZE);
    }

    #[Override]
    public function encode(array $fields): string
    {
        $out = '';

        if ($this->pendingUpdate !== null) {
            if ($this->smallestUpdate !== null && $this->smallestUpdate < $this->pendingUpdate) {
                $out .= Primitives::integer($this->smallestUpdate, 5, 0x20);
            }

            $out .= Primitives::integer($this->pendingUpdate, 5, 0x20);
            $this->pendingUpdate = null;
            $this->smallestUpdate = null;
        }

        foreach ($fields as [$name, $value]) {
            $out .= $this->field($name, $value);
        }

        return $out;
    }

    #[Override]
    public function decode(string $block): ?array
    {
        try {
            return $this->fields($block);
        } catch (EncodingError $error) {
            throw new ProtocolError(ErrorCode::CompressionError, 'the HPACK block ' . $error->getMessage());
        }
    }

    /** @return list<array{string, string}>|null */
    private function fields(string $block): ?array
    {
        $fields = [];
        $size = 0;
        $offset = 0;
        $length = strlen($block);

        while ($offset < $length) {
            $byte = ord($block[$offset]);

            if (($byte & 0x80) !== 0) {
                $field = $this->entry(Primitives::readInteger($block, $offset, 7));
            } elseif (($byte & 0x40) !== 0) {
                $field = $this->literal($block, $offset, 6);
                $this->decoderTable->add($field[0], $field[1]);
            } elseif (($byte & 0x20) !== 0) {
                if ($fields !== [] || $size > 0) {
                    throw new ProtocolError(ErrorCode::CompressionError, 'the HPACK block has a table size update after its first field');
                }

                $capacity = Primitives::readInteger($block, $offset, 5);

                if ($capacity > $this->decoderTableSize) {
                    throw new ProtocolError(ErrorCode::CompressionError, sprintf('the HPACK block sets the table size to %d, above the %d this client allows', $capacity, $this->decoderTableSize));
                }

                $this->decoderTable->resize($capacity);

                continue;
            } else {
                $field = $this->literal($block, $offset, 4);
            }

            $size += strlen($field[0]) + strlen($field[1]) + 32;

            if ($size <= $this->maxListSize) {
                $fields[] = $field;
            }
        }

        return $size > $this->maxListSize ? null : $fields;
    }

    #[Override]
    public function resize(int $peerTableSize): void
    {
        $capacity = min($peerTableSize, self::ENCODER_TABLE_SIZE);

        if ($capacity === $this->encoderCapacity) {
            return;
        }

        $this->encoderCapacity = $capacity;
        $this->encoderTable->resize($capacity);
        $this->pendingUpdate = $capacity;
        $this->smallestUpdate = min($this->smallestUpdate ?? $capacity, $capacity);
    }

    private function field(string $name, string $value): string
    {
        [$static, $staticExact] = StaticTable::find($name, $value);
        $sensitive = $this->sensitive[$name] ?? $this->sensitivity($name);

        if ($staticExact && !$sensitive) {
            return Primitives::integer($static, 7, 0x80);
        }

        if ($sensitive) {
            return $this->literalField($static, $name, $value, 4, 0x10);
        }

        [$dynamic, $dynamicExact] = $this->encoderTable->find($name, $value);
        $dynamicIndex = $dynamic > 0 ? $dynamic + count(StaticTable::ENTRIES) : 0;

        if ($dynamicExact) {
            return Primitives::integer($dynamicIndex, 7, 0x80);
        }

        $nameIndex = $static > 0 ? $static : $dynamicIndex;

        if (strlen($name) + strlen($value) + 32 > intdiv($this->encoderCapacity * 3, 4)) {
            return $this->literalField($nameIndex, $name, $value, 4, 0x00);
        }

        $encoded = $this->literalField($nameIndex, $name, $value, 6, 0x40);
        $this->encoderTable->add($name, $value);

        return $encoded;
    }

    private function sensitivity(string $name): bool
    {
        $sensitive = !str_starts_with($name, ':') && (Redaction::sensitive($name) || in_array($name, $this->credentials, true));

        if (count($this->sensitive) < self::REMEMBERED_NAMES) {
            $this->sensitive[$name] = $sensitive;
        }

        return $sensitive;
    }

    private function literalField(int $nameIndex, string $name, string $value, int $prefix, int $flags): string
    {
        $out = Primitives::integer($nameIndex, $prefix, $flags);

        if ($nameIndex === 0) {
            $out .= Primitives::string($name);
        }

        return $out . Primitives::string($value);
    }

    /** @return array{string, string} */
    private function literal(string $block, int &$offset, int $prefix): array
    {
        $index = Primitives::readInteger($block, $offset, $prefix);
        $name = $index === 0 ? Primitives::readString($block, $offset, $this->maxListSize) : $this->entry($index)[0];

        return [$name, Primitives::readString($block, $offset, $this->maxListSize)];
    }

    /** @return array{string, string} */
    private function entry(int $index): array
    {
        if ($index === 0) {
            throw new ProtocolError(ErrorCode::CompressionError, 'the HPACK block refers to index 0');
        }

        $static = count(StaticTable::ENTRIES);

        return ($index <= $static ? StaticTable::ENTRIES[$index - 1] ?? null : $this->decoderTable->get($index - $static)) ?? throw new ProtocolError(ErrorCode::CompressionError, sprintf('the HPACK block refers to index %d, past the %d entries of its tables', $index, $static + $this->decoderTable->count()));
    }
}
