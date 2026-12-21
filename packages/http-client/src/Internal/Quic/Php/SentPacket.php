<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
final readonly class SentPacket
{
    /**
     * @param list<object> $frames
     */
    public function __construct(
        public int $number,
        public Space $space,
        public int $timeSent,
        public int $size,
        public bool $ackEliciting,
        public bool $inFlight,
        public array $frames = [],
    ) {}
}
