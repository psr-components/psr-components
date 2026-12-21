<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php\Frames;

/**
 * @internal
 */
final readonly class PathChallenge
{
    public function __construct(public string $data) {}
}
