<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http2;

/**
 * @internal
 */
interface FrameCodec
{
    public function encode(Frame $frame): string;

    public function decode(string $buffer, int &$offset, int $maxFrameSize): ?Frame;
}
