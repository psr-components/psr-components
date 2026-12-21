<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
final class Reassembly
{
    private int $readOffset = 0;

    private int $buffered = 0;

    /** @var array<int, string> */
    private array $segments = [];

    public function __construct(private readonly int $limit, private readonly TransportError $code) {}

    public function add(int $offset, string $data): void
    {
        $end = $offset + \strlen($data);

        if ($end > $this->readOffset + $this->limit) {
            throw new ProtocolError($this->code, \sprintf('Received data up to offset %d, beyond the %d-byte limit past offset %d. Stop sending beyond the advertised window.', $end, $this->limit, $this->readOffset));
        }

        if ($offset < $this->readOffset) {
            $data = substr($data, $this->readOffset - $offset);
            $offset = $this->readOffset;
        }

        $cursor = $offset;
        $pieces = [];
        foreach ($this->segments as $start => $segment) {
            $segmentEnd = $start + \strlen($segment);
            if ($segmentEnd <= $cursor) {
                continue;
            }
            if ($start >= $end) {
                break;
            }
            if ($start > $cursor) {
                $pieces[$cursor] = substr($data, $cursor - $offset, $start - $cursor);
            }
            $cursor = $segmentEnd;
        }

        if ($cursor < $end) {
            $pieces[$cursor] = substr($data, $cursor - $offset);
        }

        if ([] === $pieces) {
            return;
        }

        foreach ($pieces as $start => $piece) {
            $this->segments[$start] = $piece;
            $this->buffered += \strlen($piece);
        }
        ksort($this->segments);
    }

    public function read(): string
    {
        $out = '';
        while (isset($this->segments[$this->readOffset])) {
            $segment = $this->segments[$this->readOffset];
            unset($this->segments[$this->readOffset]);
            $out .= $segment;
            $this->readOffset += \strlen($segment);
        }
        $this->buffered -= \strlen($out);

        return $out;
    }

    public function readOffset(): int
    {
        return $this->readOffset;
    }

    public function buffered(): int
    {
        return $this->buffered;
    }
}
