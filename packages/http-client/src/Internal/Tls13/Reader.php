<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

use LogicException;

/**
 * @internal
 */
final class Reader
{
    private int $offset = 0;

    public function __construct(private readonly string $bytes) {}

    public function u8(): int
    {
        return ord($this->bytes(1)[0]);
    }

    public function u16(): int
    {
        $bytes = $this->bytes(2);

        return (ord($bytes[0]) << 8) | ord($bytes[1]);
    }

    public function u24(): int
    {
        $bytes = $this->bytes(3);

        return (ord($bytes[0]) << 16) | (ord($bytes[1]) << 8) | ord($bytes[2]);
    }

    public function bytes(int $length): string
    {
        if ($length < 0) {
            throw new LogicException(sprintf('Read a length of zero or more bytes, not %d.', $length));
        }

        if ($length > strlen($this->bytes) - $this->offset) {
            throw new HandshakeFailure(Alert::DecodeError, sprintf('the server sent a handshake field of %d bytes where only %d remain', $length, strlen($this->bytes) - $this->offset));
        }

        $bytes = substr($this->bytes, $this->offset, $length);
        $this->offset += $length;

        return $bytes;
    }

    public function vector8(): string
    {
        return $this->bytes($this->u8());
    }

    public function vector16(): string
    {
        return $this->bytes($this->u16());
    }

    public function vector24(): string
    {
        return $this->bytes($this->u24());
    }

    /** @return array<int, string> */
    public function extensions(): array
    {
        $block = new self($this->vector16());
        $extensions = [];

        while (!$block->done()) {
            $type = $block->u16();

            if (array_key_exists($type, $extensions)) {
                throw new HandshakeFailure(Alert::IllegalParameter, sprintf('the server sent extension 0x%04x twice in one message', $type));
            }

            $extensions[$type] = $block->vector16();
        }

        return $extensions;
    }

    public function done(): bool
    {
        return $this->offset === strlen($this->bytes);
    }

    public function end(): void
    {
        if (!$this->done()) {
            throw new HandshakeFailure(Alert::DecodeError, sprintf('the server sent %d bytes after the end of a handshake structure', strlen($this->bytes) - $this->offset));
        }
    }
}
