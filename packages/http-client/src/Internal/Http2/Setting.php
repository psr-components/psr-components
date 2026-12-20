<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http2;

/**
 * @internal
 */
enum Setting: int
{
    case HeaderTableSize = 0x1;
    case EnablePush = 0x2;
    case MaxConcurrentStreams = 0x3;
    case InitialWindowSize = 0x4;
    case MaxFrameSize = 0x5;
    case MaxHeaderListSize = 0x6;
}
