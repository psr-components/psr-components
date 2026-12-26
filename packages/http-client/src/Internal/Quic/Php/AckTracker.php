<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;

/**
 * @internal
 */
final class AckTracker
{
    public const int MAX_RANGES = 64;

    /** @var list<array{int, int}> */
    private array $ranges = [];

    private int $floor = -1;

    private int $largestTime = 0;

    private int $largestHeld = 0;

    private int $pending = 0;

    private ?int $firstPendingTime = null;

    private ?int $immediateAt = null;

    private bool $unreported = false;

    private int $largestEliciting = -1;

    public function received(int $packetNumber, bool $ackEliciting, int $now, int $held = 0): bool
    {
        if ($packetNumber <= $this->floor || $this->contains($packetNumber)) {
            return false;
        }

        $largest = $this->ranges === [] ? null : $this->ranges[0][1];
        $outOfOrder = null !== $largest && $packetNumber !== $largest + 1;

        $this->insert($packetNumber);
        $this->unreported = true;

        if (null === $largest || $packetNumber > $largest) {
            $this->largestTime = $now;
            $this->largestHeld = $held;
        }

        if ($ackEliciting) {
            $this->largestEliciting = max($this->largestEliciting, $packetNumber);
            ++$this->pending;
            $this->firstPendingTime ??= $now;

            if ($outOfOrder || $this->pending >= 2) {
                $this->immediateAt ??= $now;
            }
        }

        return true;
    }

    public function frame(int $now, int $ackDelayExponent): ?Ack
    {
        if ([] === $this->ranges) {
            return null;
        }

        $micros = intdiv(max(0, $this->largestHeld > 0 ? $this->largestHeld - Recovery::GRANULARITY : $now - $this->largestTime), 1000);

        return new Ack($this->ranges[0][1], $micros >> $ackDelayExponent, $this->ranges);
    }

    public function due(int $maxAckDelayNs): ?int
    {
        if (null === $this->firstPendingTime) {
            return null;
        }

        return $this->immediateAt ?? $this->firstPendingTime + $maxAckDelayNs;
    }

    public function unreported(int $now, int $maxAckDelayNs): bool
    {
        return $this->unreported && ($this->largestEliciting <= $this->floor || $now - $this->largestTime <= $maxAckDelayNs);
    }

    public function unconfirmed(): bool
    {
        return $this->largestEliciting > $this->floor;
    }

    public function sent(): void
    {
        $this->unreported = false;
        $this->pending = 0;
        $this->firstPendingTime = null;
        $this->immediateAt = null;
    }

    public function acknowledged(int $largestAckedOfOurAck): void
    {
        $this->floor = max($this->floor, $largestAckedOfOurAck);
        $kept = [];
        foreach ($this->ranges as [$low, $high]) {
            if ($high <= $this->floor) {
                break;
            }
            $kept[] = [max($low, $this->floor + 1), $high];
        }
        $this->ranges = $kept;
    }

    private function contains(int $packetNumber): bool
    {
        foreach ($this->ranges as [$low, $high]) {
            if ($packetNumber > $high) {
                return false;
            }
            if ($packetNumber >= $low) {
                return true;
            }
        }

        return false;
    }

    private function insert(int $packetNumber): void
    {
        $index = 0;
        $count = \count($this->ranges);
        while ($index < $count && $this->ranges[$index][0] > $packetNumber) {
            ++$index;
        }

        $joinsAbove = $index > 0 && $this->ranges[$index - 1][0] === $packetNumber + 1;
        $joinsBelow = $index < $count && $this->ranges[$index][1] === $packetNumber - 1;

        if ($joinsAbove && $joinsBelow) {
            $this->ranges[$index - 1] = [$this->ranges[$index][0], $this->ranges[$index - 1][1]];
            array_splice($this->ranges, $index, 1);
        } elseif ($joinsAbove) {
            $this->ranges[$index - 1] = [$packetNumber, $this->ranges[$index - 1][1]];
        } elseif ($joinsBelow) {
            $this->ranges[$index] = [$this->ranges[$index][0], $packetNumber];
        } else {
            array_splice($this->ranges, $index, 0, [[$packetNumber, $packetNumber]]);
        }

        while (\count($this->ranges) > self::MAX_RANGES) {
            $dropped = array_pop($this->ranges);
            $this->floor = max($this->floor, $dropped[1]);
        }
    }
}
