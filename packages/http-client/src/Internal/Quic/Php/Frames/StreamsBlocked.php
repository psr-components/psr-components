<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php\Frames;

/**
 * @internal
 */
final readonly class StreamsBlocked
{
    public function __construct(public int $limit, public bool $bidi) {}
}
