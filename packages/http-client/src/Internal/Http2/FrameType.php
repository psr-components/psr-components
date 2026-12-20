<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http2;

/**
 * @internal
 */
enum FrameType: int
{
    case Data = 0x0;
    case Headers = 0x1;
    case Priority = 0x2;
    case RstStream = 0x3;
    case Settings = 0x4;
    case PushPromise = 0x5;
    case Ping = 0x6;
    case Goaway = 0x7;
    case WindowUpdate = 0x8;
    case Continuation = 0x9;

    public function label(): string
    {
        return match ($this) {
            self::Data => 'DATA',
            self::Headers => 'HEADERS',
            self::Priority => 'PRIORITY',
            self::RstStream => 'RST_STREAM',
            self::Settings => 'SETTINGS',
            self::PushPromise => 'PUSH_PROMISE',
            self::Ping => 'PING',
            self::Goaway => 'GOAWAY',
            self::WindowUpdate => 'WINDOW_UPDATE',
            self::Continuation => 'CONTINUATION',
        };
    }
}
