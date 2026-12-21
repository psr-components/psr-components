<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use PsrComponents\Http\Client\Internal\Quic\Php\Keys;
use PsrComponents\Http\Client\Internal\Quic\Php\Packet;
use PsrComponents\Http\Client\Internal\Quic\Php\Packets;

final class KeyPhases
{
    public bool $phase = false;

    public int $responses = 0;

    /** @var list<bool> */
    public array $received = [];

    private ?Keys $previous = null;

    private ?int $firstReceived = null;

    public function __construct(public Keys $read, public Keys $write) {}

    public function open(string $packet, int $largest, int $dcidLength): ?Packet
    {
        $opened = Packets::open($packet, $this->read, $largest, $dcidLength, $this->keys(...));

        if ($opened === null) {
            return null;
        }

        if ($opened->keyPhase !== $this->phase && !$this->old($opened->packetNumber)) {
            $this->update();
            ++$this->responses;
        }

        if ($opened->keyPhase === $this->phase) {
            $this->firstReceived ??= $opened->packetNumber;
        }

        $this->received[] = $opened->keyPhase;

        return $opened;
    }

    public function update(): void
    {
        $this->previous = $this->read;
        $this->read = $this->read->next();
        $this->write = $this->write->next();
        $this->phase = !$this->phase;
        $this->firstReceived = null;
    }

    private function keys(bool $phase, int $number): ?Keys
    {
        if ($phase === $this->phase) {
            return $this->read;
        }

        return $this->old($number) ? $this->previous : $this->read->next();
    }

    private function old(int $number): bool
    {
        return $this->previous !== null && ($this->firstReceived === null || $number < $this->firstReceived);
    }
}
