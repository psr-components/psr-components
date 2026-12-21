<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3;

/**
 * @internal
 */
final class FrameType
{
    public const int DATA = 0x00;

    public const int HEADERS = 0x01;

    public const int CANCEL_PUSH = 0x03;

    public const int SETTINGS = 0x04;

    public const int PUSH_PROMISE = 0x05;

    public const int GOAWAY = 0x07;

    public const int MAX_PUSH_ID = 0x0d;

    private const array KNOWN = [self::DATA, self::HEADERS, self::CANCEL_PUSH, self::SETTINGS, self::PUSH_PROMISE, self::GOAWAY, self::MAX_PUSH_ID];

    public static function known(int $type): bool
    {
        return in_array($type, self::KNOWN, true);
    }

    public static function http2Only(int $type): bool
    {
        return in_array($type, [0x02, 0x06, 0x08, 0x09], true);
    }
}
