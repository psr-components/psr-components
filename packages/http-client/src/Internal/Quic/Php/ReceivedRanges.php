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
     * @param list<array{int, int}> $sorted
     */
    public function __construct(array $sorted)
    {
        $from = null;
        $to = 0;

        foreach ($sorted as [$start, $end]) {
            if ($start >= $end) {
                continue;
            }

            if (null !== $from && $start <= $to) {
                $to = max($to, $end);

                continue;
            }

            if (null !== $from) {
                $this->starts[] = $from;
                $this->ends[] = $to;
            }

            $from = $start;
            $to = $end;
        }

        if (null !== $from) {
            $this->starts[] = $from;
            $this->ends[] = $to;
        }
    }

    public function add(int $start, int $end): void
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

        if ($last === $first + 1 && isset($this->starts[$first], $this->ends[$first])) {
            $this->starts[$first] = min($start, $this->starts[$first]);
            $this->ends[$first] = max($end, $this->ends[$first]);

            return;
        }

        if ($last > $first) {
            $start = min($start, $this->starts[$first]);
            $end = max($end, $this->ends[$last - 1]);
        } elseif ($count >= Reassembly::MAX_SEGMENTS) {
            throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent more than %d separate out-of-order fragments of a stream we stopped. Send data in order or fill gaps before sending further ahead.', Reassembly::MAX_SEGMENTS));
        }

        array_splice($this->starts, $first, $last - $first, [$start]);
        array_splice($this->ends, $first, $last - $first, [$end]);
    }

    public function covers(int $end): bool
    {
        return ($this->starts[0] ?? 0) === 0 && ($this->ends[0] ?? 0) >= $end;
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
