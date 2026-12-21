<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
final class Reassembly
{
    public const int MAX_SEGMENTS = 4096;

    private int $readOffset = 0;

    private int $buffered = 0;

    /** @var list<int> */
    private array $starts = [];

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

        if ('' === $data) {
            return;
        }

        $first = $this->firstTouching($offset);
        $last = $first;
        $count = \count($this->starts);
        while ($last < $count && $this->starts[$last] <= $end) {
            ++$last;
        }

        if ($first === $last) {
            if ($count >= self::MAX_SEGMENTS) {
                throw new ProtocolError($this->code, \sprintf('The peer sent more than %d separate out-of-order fragments. Send data in order or fill gaps before sending further ahead.', self::MAX_SEGMENTS));
            }
            array_splice($this->starts, $first, 0, [$offset]);
            $this->segments[$offset] = $data;
            $this->buffered += \strlen($data);

            return;
        }

        $head = $this->starts[$first];
        $headEnd = $head + \strlen($this->segments[$head]);

        if ($last === $first + 1 && $offset >= $head) {
            if ($end > $headEnd) {
                $this->segments[$head] .= substr($data, $headEnd - $offset);
                $this->buffered += $end - $headEnd;
            }

            return;
        }

        $cursor = min($offset, $head);
        $merged = $cursor;
        $parts = [];
        $removed = 0;
        for ($k = $first; $k < $last; ++$k) {
            $start = $this->starts[$k];
            $segment = $this->segments[$start];
            if ($cursor < $start) {
                $parts[] = substr($data, $cursor - $offset, $start - $cursor);
            }
            $parts[] = $segment;
            $removed += \strlen($segment);
            $cursor = $start + \strlen($segment);
            unset($this->segments[$start]);
        }
        if ($cursor < $end) {
            $parts[] = substr($data, $cursor - $offset);
        }

        $joined = implode('', $parts);
        array_splice($this->starts, $first, $last - $first, [$merged]);
        $this->segments[$merged] = $joined;
        $this->buffered += \strlen($joined) - $removed;
    }

    public function read(): string
    {
        if ([] === $this->starts || $this->starts[0] !== $this->readOffset) {
            return '';
        }

        $out = $this->segments[$this->readOffset];
        unset($this->segments[$this->readOffset]);
        array_shift($this->starts);
        $this->readOffset += \strlen($out);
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

    private function firstTouching(int $offset): int
    {
        $low = 0;
        $high = \count($this->starts);
        while ($low < $high) {
            $mid = ($low + $high) >> 1;
            $start = $this->starts[$mid];
            if ($start + \strlen($this->segments[$start]) >= $offset) {
                $high = $mid;
            } else {
                $low = $mid + 1;
            }
        }

        return $low;
    }
}
