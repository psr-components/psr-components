<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3\Qpack;

use PsrComponents\Http\Client\Internal\Fields\Primitives;
use PsrComponents\Http\Client\Internal\Redaction;

/**
 * @internal
 */
final readonly class Encoder
{
    /** @param list<string> $credentials */
    public function __construct(private array $credentials = []) {}

    /** @param list<array{string, string}> $fields */
    public function encode(array $fields): string
    {
        $out = "\x00\x00";

        foreach ($fields as [$name, $value]) {
            $out .= $this->field($name, $value);
        }

        return $out;
    }

    private function field(string $name, string $value): string
    {
        $sensitive = !str_starts_with($name, ':') && (Redaction::sensitive($name) || in_array($name, $this->credentials, true));

        if (!$sensitive && ($index = StaticTable::index($name, $value)) !== null) {
            return Primitives::integer($index, 6, 0xc0);
        }

        $never = $sensitive ? 0x10 : 0x00;
        $nameIndex = StaticTable::nameIndex($name);

        if ($nameIndex !== null) {
            return Primitives::integer($nameIndex, 4, 0x50 | ($never << 1)) . Primitives::string($value);
        }

        return Primitives::string($name, 3, 0x20 | $never) . Primitives::string($value);
    }
}
