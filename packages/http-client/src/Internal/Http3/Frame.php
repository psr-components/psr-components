<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3;

/**
 * @internal
 */
final readonly class Frame
{
    public function __construct(public int $type, public string $payload) {}
}
