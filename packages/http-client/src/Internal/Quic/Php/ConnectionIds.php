<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use PsrComponents\Http\Client\Internal\Quic\Php\Frames\NewConnectionId;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;

/**
 * @internal
 */
final class ConnectionIds
{
    private const int RESET_TOKEN_LENGTH = 16;

    private const int MIN_STATELESS_RESET = 21;

    /** @var array<int, array{string, ?string}> */
    private array $active;

    private int $current = 0;

    private int $watermark = 0;

    private bool $zeroLength;

    /** @var array<int, true> */
    private array $outstanding = [];

    /** @var array<int, true> */
    private array $acknowledged = [];

    private int $retiredBelow = 0;

    public function __construct(string $initialPeerCid, private readonly int $limit = 4)
    {
        $this->active = [0 => [$initialPeerCid, null]];
        $this->zeroLength = $initialPeerCid === '';
    }

    public function current(): string
    {
        return $this->active[$this->current][0];
    }

    public function replaceInitial(string $cid): void
    {
        $this->active[0] = [$cid, $this->active[0][1]];
        $this->zeroLength = $cid === '';
    }

    public function setInitialResetToken(string $token): void
    {
        $this->active[0] = [$this->active[0][0], $token];
    }

    public function resetToken(int $sequence): ?string
    {
        return $this->active[$sequence][1] ?? null;
    }

    /**
     * @return list<RetireConnectionId>
     */
    public function add(NewConnectionId $frame): array
    {
        if ($this->zeroLength) {
            throw new ProtocolError(TransportError::ProtocolViolation, 'The server sent NEW_CONNECTION_ID although it uses zero-length connection IDs; close the connection.');
        }

        foreach ($this->active as $sequence => [$cid, $token]) {
            if ($sequence === $frame->sequence) {
                if ($cid !== $frame->connectionId || $token !== null && $token !== $frame->resetToken) {
                    throw new ProtocolError(TransportError::ProtocolViolation, sprintf('NEW_CONNECTION_ID repeated sequence %d with a different connection ID or reset token; close the connection.', $sequence));
                }
            } elseif ($cid === $frame->connectionId) {
                throw new ProtocolError(TransportError::ProtocolViolation, sprintf('NEW_CONNECTION_ID repeated a connection ID under sequence %d; close the connection.', $frame->sequence));
            }
        }

        if ($frame->sequence < $this->watermark) {
            return $this->retire($frame->sequence);
        }

        $retired = [];
        $this->watermark = max($this->watermark, $frame->retirePriorTo);
        $this->active[$frame->sequence] = [$frame->connectionId, $frame->resetToken];
        ksort($this->active);

        foreach (array_keys($this->active) as $sequence) {
            if ($sequence < $this->watermark) {
                unset($this->active[$sequence]);
                $retired = [...$retired, ...$this->retire($sequence)];
            } elseif ($this->current < $this->watermark) {
                $this->current = $sequence;
            }
        }

        if (count($this->active) > $this->limit) {
            throw new ProtocolError(TransportError::ConnectionIdLimitError, sprintf('The server issued more than %d active connection IDs; close the connection.', $this->limit));
        }

        return $retired;
    }

    public function retirementAcked(int $sequence): void
    {
        if (!isset($this->outstanding[$sequence])) {
            return;
        }

        unset($this->outstanding[$sequence]);

        if ($sequence < $this->retiredBelow) {
            return;
        }

        $this->acknowledged[$sequence] = true;

        if (count($this->acknowledged) > 2 * $this->limit) {
            $lowest = min(array_keys($this->acknowledged));
            unset($this->acknowledged[$lowest]);
            $this->retiredBelow = max($this->retiredBelow, $lowest + 1);
        }

        while (isset($this->acknowledged[$this->retiredBelow])) {
            unset($this->acknowledged[$this->retiredBelow]);
            ++$this->retiredBelow;
        }
    }

    public function isStatelessReset(string $datagram): bool
    {
        if (strlen($datagram) < self::MIN_STATELESS_RESET) {
            return false;
        }

        $token = $this->active[$this->current][1];

        return $token !== null && hash_equals($token, substr($datagram, -self::RESET_TOKEN_LENGTH));
    }

    /**
     * @return list<RetireConnectionId>
     */
    private function retire(int $sequence): array
    {
        if ($sequence < $this->retiredBelow || isset($this->outstanding[$sequence]) || isset($this->acknowledged[$sequence])) {
            return [];
        }

        if (count($this->outstanding) >= 2 * $this->limit) {
            throw new ProtocolError(TransportError::ConnectionIdLimitError, sprintf('The server had this client retire more than %d connection IDs without acknowledging the retirements; close the connection.', 2 * $this->limit));
        }

        $this->outstanding[$sequence] = true;

        return [new RetireConnectionId($sequence)];
    }
}
