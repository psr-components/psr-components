<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
enum Epoch
{
    case Initial;
    case Handshake;
    case Application;
}
