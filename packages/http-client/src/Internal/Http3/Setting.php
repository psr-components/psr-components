<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3;

/**
 * @internal
 */
final class Setting
{
    public const int MAX_FIELD_SECTION_SIZE = 0x06;

    public const array HTTP2_ONLY = [0x00, 0x02, 0x03, 0x04, 0x05];
}
