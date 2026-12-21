<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
final class NewReno
{
    public const int MAX_DATAGRAM_SIZE = 1_200;

    public const int INITIAL_WINDOW = 12_000;

    public const int MINIMUM_WINDOW = 2 * self::MAX_DATAGRAM_SIZE;

    private int $window = self::INITIAL_WINDOW;

    private int $bytesInFlight = 0;

    private int $threshold = PHP_INT_MAX;

    private ?int $recoveryStart = null;

    private int $avoidanceCredit = 0;

    private ?int $fullAt = null;

    public function window(): int
    {
        return $this->window;
    }

    public function bytesInFlight(): int
    {
        return $this->bytesInFlight;
    }

    public function canSend(int $bytes): bool
    {
        return $this->bytesInFlight + $bytes <= $this->window;
    }

    public function sent(SentPacket $packet): void
    {
        if (!$packet->inFlight) {
            return;
        }

        $this->bytesInFlight += $packet->size;

        if ($this->bytesInFlight + self::MAX_DATAGRAM_SIZE > $this->window) {
            $this->fullAt = max($this->fullAt ?? $packet->timeSent, $packet->timeSent);
        }
    }

    /**
     * @param list<SentPacket> $packets
     */
    public function acked(array $packets): void
    {
        foreach ($packets as $packet) {
            if (!$packet->inFlight) {
                continue;
            }

            $this->bytesInFlight -= $packet->size;

            if (!$this->limited($packet->timeSent) || $this->inRecovery($packet->timeSent)) {
                continue;
            }

            if ($this->window < $this->threshold) {
                $this->window += $packet->size;

                continue;
            }

            $this->avoidanceCredit += $packet->size;
            if ($this->avoidanceCredit >= $this->window) {
                $this->avoidanceCredit -= $this->window;
                $this->window += self::MAX_DATAGRAM_SIZE;
            }
        }
    }

    /**
     * @param list<SentPacket> $packets
     */
    public function lost(array $packets, int $now, bool $persistent): void
    {
        $lastLoss = null;

        foreach ($packets as $packet) {
            if ($packet->inFlight) {
                $this->bytesInFlight -= $packet->size;
                $lastLoss = max($lastLoss ?? $packet->timeSent, $packet->timeSent);
            }
        }

        if (null !== $lastLoss && !$this->inRecovery($lastLoss)) {
            $this->recoveryStart = $now;
            $this->threshold = intdiv($this->window, 2);
            $this->window = max($this->threshold, self::MINIMUM_WINDOW);
            $this->avoidanceCredit = 0;
        }

        if ($persistent) {
            $this->window = self::MINIMUM_WINDOW;
            $this->recoveryStart = null;
        }
    }

    /**
     * @param list<SentPacket> $packets
     */
    public function discard(array $packets): void
    {
        foreach ($packets as $packet) {
            if ($packet->inFlight) {
                $this->bytesInFlight -= $packet->size;
            }
        }
    }

    private function limited(int $timeSent): bool
    {
        return null !== $this->fullAt && $timeSent <= $this->fullAt;
    }

    private function inRecovery(int $timeSent): bool
    {
        return null !== $this->recoveryStart && $timeSent <= $this->recoveryStart;
    }
}
