<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3\Qpack;

use PsrComponents\Http\Client\Internal\Fields\EncodingError;
use PsrComponents\Http\Client\Internal\Fields\Primitives;
use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Http3\ProtocolError;

/**
 * @internal
 */
final class DecoderInstructions
{
    private const int MAX_PARTIAL = 10;

    private string $pending = '';

    public function feed(string $bytes): void
    {
        $this->pending .= $bytes;
        $offset = 0;
        $length = strlen($this->pending);

        while ($offset < $length) {
            if ((ord($this->pending[$offset]) & 0xc0) !== 0x40) {
                throw self::failure(sprintf('sent QPACK decoder instruction 0x%02x, but this client never references the dynamic table', ord($this->pending[$offset])));
            }

            if (!$this->complete($offset)) {
                break;
            }

            try {
                Primitives::readInteger($this->pending, $offset, 6);
            } catch (EncodingError $error) {
                throw new ProtocolError(ErrorCode::QpackDecoderStreamError, $error->of('the stream cancellation the server sent'));
            }
        }

        $this->pending = substr($this->pending, $offset);

        if (strlen($this->pending) > self::MAX_PARTIAL) {
            throw self::failure(sprintf('sent a QPACK decoder instruction of more than %d bytes without ending it', self::MAX_PARTIAL));
        }
    }

    private function complete(int $offset): bool
    {
        if ((ord($this->pending[$offset]) & 0x3f) !== 0x3f) {
            return true;
        }

        for ($at = $offset + 1; $at < strlen($this->pending); $at++) {
            if ((ord($this->pending[$at]) & 0x80) === 0) {
                return true;
            }
        }

        return false;
    }

    private static function failure(string $fragment): ProtocolError
    {
        return new ProtocolError(ErrorCode::QpackDecoderStreamError, 'the server ' . $fragment);
    }
}
