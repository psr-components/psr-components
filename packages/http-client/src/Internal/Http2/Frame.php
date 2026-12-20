<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http2;

/**
 * @internal
 */
final readonly class Frame
{
    public const int END_STREAM = 0x1;

    public const int ACK = 0x1;

    public const int END_HEADERS = 0x4;

    public const int PADDED = 0x8;

    public const int PRIORITY = 0x20;

    public function __construct(public ?FrameType $type, public int $flags, public int $stream, public string $payload) {}

    public function has(int $flag): bool
    {
        return ($this->flags & $flag) === $flag;
    }
}
