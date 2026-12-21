<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
enum Space
{
    case Initial;
    case Handshake;
    case Application;
}
