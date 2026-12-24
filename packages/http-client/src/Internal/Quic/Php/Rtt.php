<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
final class Rtt
{
    public const int INITIAL = 100_000_000;

    private int $latest = 0;

    private int $smoothed = self::INITIAL;

    private int $variance = self::INITIAL >> 1;

    private int $min = 0;

    private bool $sampled = false;

    public function sample(int $latestNs, int $ackDelayNs, bool $handshakeConfirmed, int $maxAckDelayNs): void
    {
        $this->latest = $latestNs;

        if (!$this->sampled) {
            $this->sampled = true;
            $this->min = $latestNs;
            $this->smoothed = $latestNs;
            $this->variance = intdiv($latestNs, 2);

            return;
        }

        $this->min = min($this->min, $latestNs);

        if ($handshakeConfirmed) {
            $ackDelayNs = min($ackDelayNs, $maxAckDelayNs);
        }

        $adjusted = $latestNs - $this->min >= $ackDelayNs ? $latestNs - $ackDelayNs : $latestNs;

        $this->variance = intdiv(3 * $this->variance + abs($this->smoothed - $adjusted), 4);
        $this->smoothed = intdiv(7 * $this->smoothed + $adjusted, 8);
    }

    public function smoothed(): int
    {
        return $this->smoothed;
    }

    public function variance(): int
    {
        return $this->variance;
    }

    public function min(): int
    {
        return $this->min;
    }

    public function sampled(): bool
    {
        return $this->sampled;
    }

    public function latest(): int
    {
        return $this->latest;
    }
}
