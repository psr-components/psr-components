<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php\Frames;

/**
 * @internal
 */
final readonly class Crypto
{
    public function __construct(public int $offset, public string $data) {}
}
