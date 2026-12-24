<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use LogicException;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamDataBlocked;

/**
 * @internal
 */
final class SendStream
{
    private readonly FlowCredit $credit;

    private string $buffer = '';

    private int $base = 0;

    private int $written = 0;

    private int $sent = 0;

    private int $acked = 0;

    /** @var list<array{int, int}> */
    private array $ackedAbove = [];

    /** @var list<array{int, int}> */
    private array $lost = [];

    private ?int $finalSize = null;

    private bool $finSent = false;

    private bool $finLost = false;

    private bool $finAcked = false;

    private ?ResetStream $reset = null;

    private bool $resetAcked = false;

    public function __construct(public readonly int $id, int $maxStreamData, private readonly FlowCredit $connection)
    {
        $this->credit = new FlowCredit($maxStreamData);
    }

    public function write(string $bytes, bool $fin): int
    {
        if ($this->reset instanceof ResetStream) {
            return 0;
        }

        if (null !== $this->finalSize) {
            throw new LogicException(\sprintf('Stream %d is already finished; write to a new stream.', $this->id));
        }

        $length = \strlen($bytes);
        $accepted = min($this->credit->want($length), $this->connection->want($length));
        $this->credit->consume($accepted);
        $this->connection->consume($accepted);
        $this->buffer .= $accepted === $length ? $bytes : substr($bytes, 0, $accepted);
        $this->written += $accepted;

        if ($fin && $accepted === $length) {
            $this->finalSize = $this->written;
        }

        return $accepted;
    }

    public function next(int $maxBytes): ?Stream
    {
        if ($this->reset instanceof ResetStream) {
            return null;
        }

        if ([] !== $this->lost && $maxBytes > 0) {
            [$start, $end] = $this->lost[0];
            $length = min($end - $start, $maxBytes);

            if ($start + $length === $end) {
                array_shift($this->lost);
            } else {
                $this->lost[0] = [$start + $length, $end];
            }

            return $this->frame($start, $length);
        }

        $length = min($this->written - $this->sent, $maxBytes);

        if (0 === $length && ($this->finalSize !== $this->sent || ($this->finSent && !$this->finLost))) {
            return null;
        }

        $start = $this->sent;
        $this->sent += $length;

        return $this->frame($start, $length);
    }

    public function acked(int $offset, int $length, bool $fin): void
    {
        if ($this->reset instanceof ResetStream) {
            return;
        }

        $end = $offset + $length;
        $this->lost = self::subtract($this->lost, $offset, $end);

        if ($fin) {
            $this->finAcked = true;
            $this->finLost = false;
        }

        $start = max($offset, $this->acked);

        if ($start >= $end) {
            return;
        }

        $this->ackedAbove = self::merge($this->ackedAbove, $start, $end);

        if ($this->ackedAbove[0][0] === $this->acked) {
            $this->acked = $this->ackedAbove[0][1];
            array_shift($this->ackedAbove);
        }

        if (2 * ($this->acked - $this->base) >= \strlen($this->buffer)) {
            $this->buffer = substr($this->buffer, $this->acked - $this->base);
            $this->base = $this->acked;
        }
    }

    public function lost(int $offset, int $length, bool $fin): bool
    {
        if ($this->reset instanceof ResetStream) {
            return false;
        }

        if ($fin && !$this->finAcked) {
            $this->finLost = true;
        }

        $start = max($offset, $this->acked);
        $pieces = $start < $offset + $length ? [[$start, $offset + $length]] : [];

        foreach ($this->ackedAbove as [$ackedStart, $ackedEnd]) {
            $pieces = self::subtract($pieces, $ackedStart, $ackedEnd);
        }

        foreach ($pieces as [$pieceStart, $pieceEnd]) {
            $this->lost = self::merge($this->lost, $pieceStart, $pieceEnd);
        }

        return $pieces !== [];
    }

    public function reset(int $code): ?ResetStream
    {
        if (!$this->reset instanceof ResetStream) {
            if ($this->done()) {
                return null;
            }

            $this->reset = new ResetStream($this->id, $code, $this->written);
            $this->buffer = '';
            $this->lost = [];
            $this->ackedAbove = [];
        }

        return $this->reset;
    }

    public function stopped(int $code): ?ResetStream
    {
        return $this->reset instanceof ResetStream ? null : $this->reset($code);
    }

    public function lostReset(): ?ResetStream
    {
        return $this->resetAcked ? null : $this->reset;
    }

    public function resetAcknowledged(): void
    {
        $this->resetAcked = $this->reset instanceof ResetStream;
    }

    public function writable(): int
    {
        if ($this->reset instanceof ResetStream || null !== $this->finalSize) {
            return 0;
        }

        return min($this->credit->available(), $this->connection->available());
    }

    public function credit(int $maxStreamData): void
    {
        $this->credit->raise($maxStreamData);
    }

    public function blocked(): ?StreamDataBlocked
    {
        $limit = $this->reset instanceof ResetStream ? null : $this->credit->blocked();

        return null === $limit ? null : new StreamDataBlocked($this->id, $limit);
    }

    public function done(): bool
    {
        return $this->reset instanceof ResetStream ? $this->resetAcked : $this->finAcked && $this->acked === $this->finalSize;
    }

    public function buffered(): int
    {
        return \strlen($this->buffer);
    }

    public function unacknowledged(): int
    {
        return $this->reset instanceof ResetStream ? 0 : $this->written - $this->acked;
    }

    private function frame(int $start, int $length): Stream
    {
        $fin = $this->finalSize === $start + $length;

        if ($fin) {
            $this->finSent = true;
            $this->finLost = false;
        }

        return new Stream($this->id, $start, substr($this->buffer, $start - $this->base, $length), $fin);
    }

    /**
     * @param list<array{int, int}> $ranges
     *
     * @return list<array{int, int}>
     */
    private static function merge(array $ranges, int $start, int $end): array
    {
        $merged = [];
        $placed = false;

        foreach ($ranges as [$rangeStart, $rangeEnd]) {
            if ($rangeEnd < $start) {
                $merged[] = [$rangeStart, $rangeEnd];
            } elseif ($rangeStart > $end) {
                if (!$placed) {
                    $merged[] = [$start, $end];
                    $placed = true;
                }
                $merged[] = [$rangeStart, $rangeEnd];
            } else {
                $start = min($start, $rangeStart);
                $end = max($end, $rangeEnd);
            }
        }

        if (!$placed) {
            $merged[] = [$start, $end];
        }

        return $merged;
    }

    /**
     * @param list<array{int, int}> $ranges
     *
     * @return list<array{int, int}>
     */
    private static function subtract(array $ranges, int $start, int $end): array
    {
        $kept = [];

        foreach ($ranges as [$rangeStart, $rangeEnd]) {
            if ($rangeEnd <= $start || $rangeStart >= $end) {
                $kept[] = [$rangeStart, $rangeEnd];

                continue;
            }

            if ($rangeStart < $start) {
                $kept[] = [$rangeStart, $start];
            }

            if ($rangeEnd > $end) {
                $kept[] = [$end, $rangeEnd];
            }
        }

        return $kept;
    }
}
