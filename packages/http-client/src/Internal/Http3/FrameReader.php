<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3;

use PsrComponents\Http\Client\Internal\Quic\VarInt;

/**
 * @internal
 */
final class FrameReader
{
    private string $buffer = '';

    private ?int $type = null;

    private int $remaining = 0;

    private bool $skipping = false;

    private int $position = 0;

    public function __construct(private readonly int $maxPayload) {}

    public function push(string $bytes): void
    {
        if ($this->position > 0) {
            $this->buffer = substr($this->buffer, $this->position);
            $this->position = 0;
        }

        $this->buffer .= $bytes;
    }

    public function next(): ?Frame
    {
        while (true) {
            if ($this->type === null && !$this->readHeader()) {
                return null;
            }

            if ($this->type === FrameType::DATA && $this->remaining === 0) {
                $this->type = null;

                continue;
            }

            if ($this->skipping) {
                $this->discard();

                if ($this->remaining > 0) {
                    return null;
                }

                $this->type = null;
                $this->skipping = false;

                continue;
            }

            if ($this->type === FrameType::DATA) {
                return $this->takeData();
            }

            if (strlen($this->buffer) - $this->position < $this->remaining) {
                return null;
            }

            $frame = new Frame((int) $this->type, substr($this->buffer, $this->position, $this->remaining));
            $this->position += $this->remaining;
            $this->type = null;
            $this->remaining = 0;

            return $frame;
        }
    }

    public function midFrame(): bool
    {
        return strlen($this->buffer) > $this->position || $this->type !== null;
    }

    private function readHeader(): bool
    {
        $offset = $this->position;
        $type = VarInt::read($this->buffer, $offset);
        $length = $type === null ? null : VarInt::read($this->buffer, $offset);

        if ($type === null || $length === null) {
            return false;
        }

        if (FrameType::http2Only($type)) {
            throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('The server sent frame type 0x%x, which exists only in HTTP/2; HTTP/3 forbids it on every stream.', $type));
        }

        $known = in_array($type, [FrameType::DATA, FrameType::HEADERS, FrameType::CANCEL_PUSH, FrameType::SETTINGS, FrameType::PUSH_PROMISE, FrameType::GOAWAY, FrameType::MAX_PUSH_ID], true);

        if ($known && $type !== FrameType::DATA && $length > $this->maxPayload) {
            throw new ProtocolError(ErrorCode::ExcessiveLoad, sprintf('The server sent frame type 0x%x declaring %d bytes, above the %d-byte limit this client accepts; send smaller header sections.', $type, $length, $this->maxPayload));
        }

        $this->position = $offset;
        $this->type = $type;
        $this->skipping = !$known;
        $this->remaining = $length;

        return true;
    }

    private function takeData(): ?Frame
    {
        $available = strlen($this->buffer) - $this->position;

        if ($available === 0) {
            return null;
        }

        $length = min($available, $this->remaining);
        $piece = substr($this->buffer, $this->position, $length);
        $this->position += $length;
        $this->remaining -= $length;

        if ($this->remaining === 0) {
            $this->type = null;
        }

        return new Frame(FrameType::DATA, $piece);
    }

    private function discard(): void
    {
        $count = min(strlen($this->buffer) - $this->position, $this->remaining);
        $this->position += $count;
        $this->remaining -= $count;
    }
}
