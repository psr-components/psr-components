<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3;

/**
 * @internal
 */
final class Setting
{
    public const int QPACK_MAX_TABLE_CAPACITY = 0x01;

    public const int MAX_FIELD_SECTION_SIZE = 0x06;

    public const int QPACK_BLOCKED_STREAMS = 0x07;
}
