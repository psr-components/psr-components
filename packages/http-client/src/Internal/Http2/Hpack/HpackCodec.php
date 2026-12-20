<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http2\Hpack;

/**
 * @internal
 */
interface HpackCodec
{
    /** @param list<array{string, string}> $fields */
    public function encode(array $fields): string;

    /** @return list<array{string, string}>|null */
    public function decode(string $block): ?array;

    public function resize(int $peerTableSize): void;
}
