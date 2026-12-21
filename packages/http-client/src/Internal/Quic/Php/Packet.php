<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
final readonly class Packet
{
    public function __construct(
        public PacketType $type,
        public int $version,
        public string $dcid,
        public string $scid,
        public string $token,
        public int $packetNumber,
        public bool $keyPhase,
        public string $payload,
    ) {}
}
