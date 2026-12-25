<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;

/**
 * @internal
 */
final class Recovery
{
    public const int PACKET_THRESHOLD = 3;

    public const int GRANULARITY = 1_000_000;

    public const int PERSISTENT_CONGESTION_THRESHOLD = 3;

    public const int MAX_BACKOFF_EXPONENT = 16;

    public const int MAX_RTT = 3_600_000_000_000;

    public const int MAX_UNACKED_ACK_ONLY = 64;

    private const int PROBES = 2;

    private int $ackDelayExponent = 3;

    /** @var array<string, array<int, SentPacket>> */
    private array $sent = ['Initial' => [], 'Handshake' => [], 'Application' => []];

    /** @var array<string, array<int, true>> */
    private array $ackOnly = ['Initial' => [], 'Handshake' => [], 'Application' => []];

    /** @var array<string, int> */
    private array $largestSent = [];

    /** @var array<string, int> */
    private array $largestAcked = [];

    /** @var array<string, int> */
    private array $lossTime = [];

    /** @var array<string, int> */
    private array $lastAckEliciting = [];

    /** @var array<string, int> */
    private array $ackElicitingInFlight = ['Initial' => 0, 'Handshake' => 0, 'Application' => 0];

    private int $ptoCount = 0;

    private ?int $armedAt = null;

    private ?int $firstSampleAt = null;

    private bool $handshakeAcked = false;

    private bool $complete = false;

    public function __construct(private readonly Rtt $rtt, private readonly NewReno $cc, private int $maxAckDelayNs) {}

    public function peerParameters(int $ackDelayExponent, int $maxAckDelayNs): void
    {
        $this->ackDelayExponent = $ackDelayExponent;
        $this->maxAckDelayNs = $maxAckDelayNs;
    }

    public function handshakeComplete(): void
    {
        $this->complete = true;

        if ($this->handshakeAcked) {
            $this->ptoCount = 0;
        }
    }

    public function sent(SentPacket $packet): void
    {
        $space = $packet->space->name;
        $this->sent[$space][$packet->number] = $packet;
        $this->largestSent[$space] = $packet->number;

        if (!$packet->inFlight) {
            if (!$packet->ackEliciting) {
                $this->ackOnly[$space][$packet->number] = true;

                if (\count($this->ackOnly[$space]) > self::MAX_UNACKED_ACK_ONLY) {
                    $oldest = array_key_first($this->ackOnly[$space]);
                    unset($this->ackOnly[$space][$oldest], $this->sent[$space][$oldest]);
                }
            }

            return;
        }

        if ($packet->ackEliciting) {
            $this->lastAckEliciting[$space] = $packet->timeSent;
            ++$this->ackElicitingInFlight[$space];
        }

        $this->cc->sent($packet);
        $this->armedAt = $packet->timeSent;
    }

    /**
     * @return array{list<SentPacket>, list<SentPacket>}
     */
    public function acked(Space $space, Ack $ack, int $now, bool $handshakeConfirmed): array
    {
        $name = $space->name;

        if (!isset($this->largestSent[$name]) || $ack->largest > $this->largestSent[$name]) {
            throw new ProtocolError(TransportError::ProtocolViolation, \sprintf('The peer acknowledged packet %d in the %s space, which we never sent; close the connection with PROTOCOL_VIOLATION.', $ack->largest, $name), null === $ack->ecn ? 0x02 : 0x03);
        }

        $this->largestAcked[$name] = max($this->largestAcked[$name] ?? $ack->largest, $ack->largest);

        if (Space::Handshake === $space) {
            $this->handshakeAcked = true;
        }

        $acked = $this->removeAcked($name, $ack->ranges);
        if ([] === $acked) {
            return [[], []];
        }

        $newest = $acked[\count($acked) - 1];
        if ($newest->number === $ack->largest && array_any($acked, static fn(SentPacket $packet): bool => $packet->ackEliciting)) {
            $this->rtt->sample(min($now - $newest->timeSent, self::MAX_RTT), $this->ackDelay($space, $ack->delay), $handshakeConfirmed, $this->maxAckDelayNs);
            $this->firstSampleAt ??= $now;
        }

        $lost = $this->detectLost($name, $now);
        $this->lose($lost, $now);
        $this->cc->acked($acked);

        if ($this->settled($handshakeConfirmed)) {
            $this->ptoCount = 0;
        }

        $this->armedAt = $now;

        return [$acked, $lost];
    }

    public function timer(bool $handshakeConfirmed): ?int
    {
        [$lossTime] = $this->earliestLoss();
        if (null !== $lossTime) {
            return $lossTime;
        }

        if (0 === array_sum($this->ackElicitingInFlight) && $this->settled($handshakeConfirmed)) {
            return null;
        }

        return $this->probe($handshakeConfirmed)[0];
    }

    /**
     * @return array{list<SentPacket>, int, ?Space}
     */
    public function timeout(int $now, bool $handshakeConfirmed, bool $hasHandshakeKeys): array
    {
        [$lossTime, $lossSpace] = $this->earliestLoss();
        if (null !== $lossTime) {
            if ($lossTime > $now) {
                return [[], 0, null];
            }

            $lost = $this->detectLost($lossSpace, $now);
            $this->lose($lost, $now);
            $this->armedAt = $now;

            return [$lost, 0, null];
        }

        $at = $this->timer($handshakeConfirmed);
        if (null === $at || $at > $now) {
            return [[], 0, null];
        }

        [, $space] = $this->probe($handshakeConfirmed);
        ++$this->ptoCount;
        $this->armedAt = $now;

        if (null === $space) {
            return [[], 1, $hasHandshakeKeys ? Space::Handshake : Space::Initial];
        }

        return [[], self::PROBES, $space];
    }

    public function discard(Space $space): void
    {
        $name = $space->name;
        $this->cc->discard(array_values($this->sent[$name]));
        $this->sent[$name] = [];
        $this->ackOnly[$name] = [];
        $this->ackElicitingInFlight[$name] = 0;
        unset($this->lossTime[$name], $this->lastAckEliciting[$name]);
        $this->ptoCount = 0;
    }

    public function oldest(Space $space): ?SentPacket
    {
        return array_find($this->sent[$space->name], static fn(SentPacket $packet): bool => $packet->ackEliciting && $packet->inFlight);
    }

    public function tracked(): int
    {
        return array_sum(array_map(\count(...), $this->sent));
    }

    public function pto(): int
    {
        return $this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY) + $this->maxAckDelayNs;
    }

    public function ptoCount(): int
    {
        return $this->ptoCount;
    }

    /**
     * @param list<array{int, int}> $ranges
     * @return list<SentPacket>
     */
    private function removeAcked(string $space, array $ranges): array
    {
        $ascending = array_reverse($ranges);
        $count = \count($ascending);
        $index = 0;
        $acked = [];

        foreach ($this->sent[$space] as $number => $packet) {
            while ($index < $count && $ascending[$index][1] < $number) {
                ++$index;
            }

            if ($index === $count) {
                break;
            }

            if ($number >= $ascending[$index][0]) {
                $acked[] = $this->remove($packet);
            }
        }

        return $acked;
    }

    /**
     * @return list<SentPacket>
     */
    private function detectLost(string $space, int $now): array
    {
        unset($this->lossTime[$space]);
        $largest = $this->largestAcked[$space] ?? -1;
        $delay = max(intdiv(9 * max($this->rtt->latest(), $this->rtt->smoothed()), 8), self::GRANULARITY);
        $lostBefore = $now - $delay;
        $lost = [];

        foreach ($this->sent[$space] as $number => $packet) {
            if ($number > $largest) {
                break;
            }

            if ($packet->timeSent <= $lostBefore || $largest >= $number + self::PACKET_THRESHOLD) {
                $lost[] = $this->remove($packet);

                continue;
            }

            $this->lossTime[$space] = min($this->lossTime[$space] ?? PHP_INT_MAX, $packet->timeSent + $delay);
        }

        return $lost;
    }

    private function remove(SentPacket $packet): SentPacket
    {
        $space = $packet->space->name;
        unset($this->sent[$space][$packet->number], $this->ackOnly[$space][$packet->number]);

        if ($packet->ackEliciting && $packet->inFlight) {
            --$this->ackElicitingInFlight[$space];
        }

        return $packet;
    }

    /**
     * @param list<SentPacket> $lost
     */
    private function lose(array $lost, int $now): void
    {
        if ([] !== $lost) {
            $this->cc->lost($lost, $now, $this->persistent($lost));
        }
    }

    /**
     * @param list<SentPacket> $lost
     */
    private function persistent(array $lost): bool
    {
        if (null === $this->firstSampleAt) {
            return false;
        }

        $duration = ($this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY) + $this->maxAckDelayNs) * self::PERSISTENT_CONGESTION_THRESHOLD;
        $start = null;
        $previous = null;

        foreach ($lost as $packet) {
            if ($packet->timeSent <= $this->firstSampleAt) {
                continue;
            }

            if (null !== $previous && $packet->number !== $previous + 1) {
                $start = null;
            }

            $previous = $packet->number;

            if (!$packet->ackEliciting) {
                continue;
            }

            $start ??= $packet->timeSent;

            if ($packet->timeSent - $start > $duration) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{?int, string}
     */
    private function earliestLoss(): array
    {
        $time = null;
        $space = Space::Initial->name;

        foreach ($this->lossTime as $candidate => $at) {
            if (null === $time || $at < $time) {
                $time = $at;
                $space = $candidate;
            }
        }

        return [$time, $space];
    }

    /**
     * @return array{?int, ?Space}
     */
    private function probe(bool $handshakeConfirmed): array
    {
        $backoff = 1 << min($this->ptoCount, self::MAX_BACKOFF_EXPONENT);
        $duration = ($this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY)) * $backoff;

        if (0 === array_sum($this->ackElicitingInFlight)) {
            return [null === $this->armedAt ? null : $this->armedAt + $duration, null];
        }

        $time = null;
        $space = null;

        foreach (Space::cases() as $candidate) {
            if (0 === $this->ackElicitingInFlight[$candidate->name]) {
                continue;
            }

            if (Space::Application === $candidate) {
                if (!$handshakeConfirmed) {
                    break;
                }

                $duration += $this->maxAckDelayNs * $backoff;
            }

            $at = ($this->lastAckEliciting[$candidate->name] ?? 0) + $duration;
            if (null === $time || $at < $time) {
                $time = $at;
                $space = $candidate;
            }
        }

        return [$time, $space];
    }

    private function settled(bool $handshakeConfirmed): bool
    {
        return $handshakeConfirmed || ($this->handshakeAcked && $this->complete);
    }

    private function ackDelay(Space $space, int $delay): int
    {
        if (Space::Initial === $space) {
            return 0;
        }

        if ($delay > intdiv(PHP_INT_MAX, 1_000) >> $this->ackDelayExponent) {
            return PHP_INT_MAX;
        }

        return ($delay << $this->ackDelayExponent) * 1_000;
    }
}
