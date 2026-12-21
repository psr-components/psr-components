<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php\Frames;

/**
 * @internal
 */
final readonly class ConnectionClose
{
    public function __construct(public bool $application, public int $code, public int $frameType, public string $reason) {}
}
