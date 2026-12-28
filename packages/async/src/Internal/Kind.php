<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

/** @internal */
enum Kind
{
    case Tcp;
    case Udp;
    case Unix;
}
