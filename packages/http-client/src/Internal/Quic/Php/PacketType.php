<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
enum PacketType
{
    case Initial;
    case ZeroRtt;
    case Handshake;
    case Retry;
    case OneRtt;
    case VersionNegotiation;
}
