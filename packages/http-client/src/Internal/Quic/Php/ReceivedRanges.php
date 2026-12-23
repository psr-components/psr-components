<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
final class ReceivedRanges
{
    /** @var list<int> */
    private array $starts = [];

    /** @var list<int> */
    private array $ends = [];

    /**
     * @param list<array{int, int}> $ranges
     */
    public function __construct(array $ranges)
    {
        foreach ($ranges as [$start, $end]) {
            $this->insert($start, $end, false);
        }
    }

    public function add(int $start, int $end): void
    {
        $this->insert($start, $end, true);
    }

    public function covers(int $end): bool
    {
        return ($this->starts[0] ?? 0) === 0 && ($this->ends[0] ?? 0) >= $end;
    }

    private function insert(int $start, int $end, bool $capped): void
    {
        if ($start >= $end) {
            return;
        }

        $first = $this->firstEndingAtOrAfter($start);
        $last = $first;
        $count = \count($this->starts);

        while ($last < $count && $this->starts[$last] <= $end) {
            ++$last;
        }

        if ($last > $first) {
            $start = min($start, $this->starts[$first]);
            $end = max($end, $this->ends[$last - 1]);
        } elseif ($capped && $count >= Reassembly::MAX_SEGMENTS) {
            throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent more than %d separate out-of-order fragments of a stream we stopped. Send data in order or fill gaps before sending further ahead.', Reassembly::MAX_SEGMENTS));
        }

        array_splice($this->starts, $first, $last - $first, [$start]);
        array_splice($this->ends, $first, $last - $first, [$end]);
    }

    private function firstEndingAtOrAfter(int $offset): int
    {
        $low = 0;
        $high = \count($this->ends);

        while ($low < $high) {
            $mid = ($low + $high) >> 1;

            if ($this->ends[$mid] >= $offset) {
                $high = $mid;
            } else {
                $low = $mid + 1;
            }
        }

        return $low;
    }
}
