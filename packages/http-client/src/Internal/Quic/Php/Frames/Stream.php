<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php\Frames;

/**
 * @internal
 */
final readonly class Stream
{
    public function __construct(public int $streamId, public int $offset, public string $data, public bool $fin) {}
}
