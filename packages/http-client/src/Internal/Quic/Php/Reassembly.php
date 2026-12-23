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

        $cursor = $offset;
        $pieces = [];
        $count = \count($this->starts);
        for ($k = $this->firstEndingAfter($offset); $k < $count && $this->starts[$k] < $end; ++$k) {
            $start = $this->starts[$k];
            if ($start > $cursor) {
                $pieces[$cursor] = substr($data, $cursor - $offset, $start - $cursor);
            }
            $cursor = $start + \strlen($this->segments[$start]);
        }
        if ($cursor < $end) {
            $pieces[$cursor] = substr($data, $cursor - $offset);
        }

        foreach ($pieces as $start => $piece) {
            $this->insert($start, $piece);
        }
    }

    public function read(): string
    {
        $out = '';
        $taken = 0;
        foreach ($this->starts as $start) {
            if ($start !== $this->readOffset) {
                break;
            }
            $segment = $this->segments[$start];
            unset($this->segments[$start]);
            $out .= $segment;
            $this->readOffset += \strlen($segment);
            ++$taken;
        }
        array_splice($this->starts, 0, $taken);
        $this->buffered -= \strlen($out);

        return $out;
    }

    public function readOffset(): int
    {
        return $this->readOffset;
    }

    /**
     * @return list<array{int, int}>
     */
    public function ranges(): array
    {
        $ranges = [[0, $this->readOffset]];

        foreach ($this->starts as $start) {
            $ranges[] = [$start, $start + \strlen($this->segments[$start])];
        }

        return $ranges;
    }

    public function buffered(): int
    {
        return $this->buffered;
    }

    private function insert(int $start, string $piece): void
    {
        $index = $this->firstEndingAfter($start);
        $previous = $index - 1;

        if ($previous >= 0 && $this->starts[$previous] + \strlen($this->segments[$this->starts[$previous]]) === $start) {
            $this->segments[$this->starts[$previous]] .= $piece;
        } else {
            if (\count($this->starts) >= self::MAX_SEGMENTS) {
                throw new ProtocolError($this->code, \sprintf('The peer sent more than %d separate out-of-order fragments. Send data in order or fill gaps before sending further ahead.', self::MAX_SEGMENTS));
            }
            array_splice($this->starts, $index, 0, [$start]);
            $this->segments[$start] = $piece;
        }

        $this->buffered += \strlen($piece);
    }

    private function firstEndingAfter(int $offset): int
    {
        $low = 0;
        $high = \count($this->starts);
        while ($low < $high) {
            $mid = ($low + $high) >> 1;
            $start = $this->starts[$mid];
            if ($start + \strlen($this->segments[$start]) > $offset) {
                $high = $mid;
            } else {
                $low = $mid + 1;
            }
        }

        return $low;
    }
}
