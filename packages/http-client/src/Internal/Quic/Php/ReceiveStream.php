<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;

/**
 * @internal
 */
final class ReceiveStream
{
    private readonly FlowCredit $credit;

    private ?Reassembly $reassembly;

    private int $highest = 0;

    private ?int $finalSize = null;

    private ?int $resetCode = null;

    private bool $resetRead = false;

    private ?StopSending $stop = null;

    private bool $stopAcknowledged = false;

    private int $contiguous = 0;

    public function __construct(public readonly int $id, private readonly int $window)
    {
        $this->credit = new FlowCredit($window);
        $this->reassembly = new Reassembly($window, TransportError::FlowControlError);
    }

    public function data(Stream $frame): int
    {
        $end = $frame->offset + \strlen($frame->data);
        $grown = $this->account($end, $frame->fin);
        $this->reassembly?->add($frame->offset, $frame->data);

        if ($frame->offset <= $this->contiguous && $end > $this->contiguous) {
            $this->contiguous = $end;
        }

        return $grown;
    }

    public function reset(ResetStream $frame): int
    {
        $whole = $this->finished() || ($this->reassembly instanceof Reassembly && $this->reassembly->readOffset() + $this->reassembly->buffered() === $this->finalSize);
        $grown = $this->account($frame->finalSize, true);

        if (!$whole) {
            $this->resetCode = $frame->errorCode;
            $this->reassembly = null;
        }

        return $grown;
    }

    public function read(): string
    {
        if (!$this->reassembly instanceof Reassembly) {
            $this->resetRead = null !== $this->resetCode;

            return '';
        }

        return $this->reassembly->read();
    }

    public function finished(): bool
    {
        return null !== $this->resetCode || $this->consumed() === $this->finalSize;
    }

    public function resetCode(): ?int
    {
        return $this->resetCode;
    }

    public function resetFinalSize(): ?int
    {
        return null === $this->resetCode ? null : $this->finalSize;
    }

    public function stop(int $code): ?StopSending
    {
        if ($this->reassembly instanceof Reassembly) {
            $this->contiguous = $this->reassembly->readOffset() + \strlen($this->reassembly->read());
            $this->reassembly = null;
        }

        if ($this->stop instanceof StopSending) {
            return null;
        }

        $this->stop = new StopSending($this->id, $code);

        return null === $this->resetCode ? $this->stop : null;
    }

    public function lostStop(): ?StopSending
    {
        return $this->settled() ? null : $this->stop;
    }

    public function stopAcknowledged(): void
    {
        $this->stopAcknowledged = true;
    }

    public function update(): ?MaxStreamData
    {
        if (null !== $this->finalSize) {
            return null;
        }

        $maximum = $this->credit->advance($this->consumed(), $this->window);

        return null === $maximum ? null : new MaxStreamData($this->id, $maximum);
    }

    public function maximum(): ?MaxStreamData
    {
        return null === $this->finalSize ? new MaxStreamData($this->id, $this->credit->limit()) : null;
    }

    public function consumed(): int
    {
        return $this->reassembly?->readOffset() ?? $this->highest;
    }

    public function done(): bool
    {
        return $this->finished() && (null === $this->resetCode ? !$this->stop instanceof StopSending || $this->settled() : $this->resetRead || $this->stop instanceof StopSending);
    }

    private function settled(): bool
    {
        return null !== $this->resetCode || $this->stopAcknowledged || $this->contiguous === $this->finalSize;
    }

    private function account(int $end, bool $fin): int
    {
        if (null !== $this->finalSize && ($end > $this->finalSize || ($fin && $end !== $this->finalSize))) {
            throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer sent stream %d data or a final size of %d against the final size %d it set; close the connection.', $this->id, $end, $this->finalSize));
        }

        if ($fin && $end < $this->highest) {
            throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer set stream %d final size to %d after sending data up to %d; close the connection.', $this->id, $end, $this->highest));
        }

        if ($end > $this->credit->limit()) {
            throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent stream %d data up to offset %d, beyond the MAX_STREAM_DATA %d we advertised; close the connection.', $this->id, $end, $this->credit->limit()));
        }

        $grown = max(0, $end - $this->highest);
        $this->highest += $grown;

        if ($fin) {
            $this->finalSize = $end;
        }

        return $grown;
    }
}
