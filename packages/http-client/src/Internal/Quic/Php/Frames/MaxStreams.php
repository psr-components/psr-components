<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php\Frames;

/**
 * @internal
 */
final readonly class MaxStreams
{
    public function __construct(public int $maximum, public bool $bidi) {}
}
