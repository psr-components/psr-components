<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http1;

/**
 * @internal
 */
enum FramingKind
{
    case None;
    case Length;
    case Chunked;
    case UntilClose;
}
