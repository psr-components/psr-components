<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3;

/**
 * @internal
 */
enum ErrorCode: int
{
    case NoError = 0x100;
    case GeneralProtocolError = 0x101;
    case InternalError = 0x102;
    case StreamCreationError = 0x103;
    case ClosedCriticalStream = 0x104;
    case FrameUnexpected = 0x105;
    case FrameError = 0x106;
    case ExcessiveLoad = 0x107;
    case IdError = 0x108;
    case SettingsError = 0x109;
    case MissingSettings = 0x10a;
    case RequestRejected = 0x10b;
    case RequestCancelled = 0x10c;
    case RequestIncomplete = 0x10d;
    case MessageError = 0x10e;
    case ConnectError = 0x10f;
    case VersionFallback = 0x110;
    case QpackDecompressionFailed = 0x200;
    case QpackEncoderStreamError = 0x201;
    case QpackDecoderStreamError = 0x202;

    public static function describe(int $code): string
    {
        $known = self::tryFrom($code);

        return $known === null ? sprintf('error code 0x%x', $code) : sprintf('%s (0x%x)', $known->label(), $code);
    }

    public function label(): string
    {
        $name = strtoupper((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $this->name));

        return $this->value >= 0x200 ? $name : 'H3_' . $name;
    }
}
