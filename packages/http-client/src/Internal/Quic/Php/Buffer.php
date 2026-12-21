<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
final class Buffer
{
    private int $offset = 0;

    private readonly int $length;

    public function __construct(private readonly string $bytes, private readonly TransportError|int $code = TransportError::FrameEncodingError)
    {
        $this->length = strlen($bytes);
    }

    public function u8(): int
    {
        return ord($this->bytes(1)[0]);
    }

    public function u16(): int
    {
        $bytes = $this->bytes(2);

        return (ord($bytes[0]) << 8) | ord($bytes[1]);
    }

    public function u32(): int
    {
        $bytes = $this->bytes(4);

        return (ord($bytes[0]) << 24) | (ord($bytes[1]) << 16) | (ord($bytes[2]) << 8) | ord($bytes[3]);
    }

    public function varint(): int
    {
        $first = ord($this->bytes(1)[0]);
        $value = $first & 0x3f;

        for ($remaining = (1 << ($first >> 6)) - 1; $remaining > 0; --$remaining) {
            $value = ($value << 8) | ord($this->bytes(1)[0]);
        }

        return $value;
    }

    public function bytes(int $count): string
    {
        if ($count < 0 || $count > $this->length - $this->offset) {
            throw new ProtocolError($this->code, sprintf('Needed %d bytes at offset %d of %d; the peer sent a truncated field, so close the connection.', $count, $this->offset, $this->length));
        }

        $slice = substr($this->bytes, $this->offset, $count);
        $this->offset += $count;

        return $slice;
    }

    public function rest(): string
    {
        return $this->bytes($this->remaining());
    }

    public function remaining(): int
    {
        return $this->length - $this->offset;
    }

    public function offset(): int
    {
        return $this->offset;
    }

    public function done(): bool
    {
        return $this->offset === $this->length;
    }
}
