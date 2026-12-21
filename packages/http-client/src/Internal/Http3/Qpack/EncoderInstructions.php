<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3\Qpack;

use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Http3\ProtocolError;

/**
 * @internal
 */
final class EncoderInstructions
{
    public function feed(string $bytes): void
    {
        for ($offset = 0, $length = strlen($bytes); $offset < $length; $offset++) {
            if ($bytes[$offset] !== "\x20") {
                throw new ProtocolError(ErrorCode::QpackEncoderStreamError, sprintf('the server sent QPACK encoder instruction 0x%02x, but this client allows a dynamic table capacity of 0 only and no inserts', ord($bytes[$offset])));
            }
        }
    }
}
