<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php\Frames;

/**
 * @internal
 */
final readonly class Ack
{
    /**
     * @param list<array{int, int}> $ranges [low, high], largest first
     * @param array{int, int, int}|null $ecn
     */
    public function __construct(
        public int $largest,
        public int $delay,
        public array $ranges,
        public ?array $ecn = null,
    ) {}
}
