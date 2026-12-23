<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Failures;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;

/**
 * @internal
 */
final class Lifecycle
{
    private const int MAX_IDLE_TIMEOUT_MS = 86_400_000;

    private const int CLOSE_INTERVAL_NS = 10_000_000;

    private const int NS_PER_MS = 1_000_000;

    private const int PTO_PERIODS = 3;

    private ?Failure $failure = null;

    /** @var array{PacketSpace, ConnectionClose}|null */
    private ?array $close = null;

    private bool $closeDue = false;

    private ?int $lastClose = null;

    private ?int $closingUntil = null;

    private int $idleTimeoutMs;

    private ?int $idleSince = null;

    private bool $replied = false;

    private bool $sentSinceReceived = false;

    private bool $keepAlive = false;

    private ?int $pinged = null;

    public function __construct(private readonly Recovery $recovery, int $idleTimeoutMs)
    {
        $this->idleTimeoutMs = min($idleTimeoutMs, self::MAX_IDLE_TIMEOUT_MS);
    }

    public function negotiate(int $peerIdleTimeoutMs): void
    {
        $peer = min($peerIdleTimeoutMs, self::MAX_IDLE_TIMEOUT_MS);
        $this->idleTimeoutMs = $this->idleTimeoutMs === 0 ? $peer : ($peer === 0 ? $this->idleTimeoutMs : min($this->idleTimeoutMs, $peer));
    }

    public function keepAlive(bool $on): void
    {
        $this->keepAlive = $on;
    }

    public function pingDue(int $now): bool
    {
        $ping = $this->ping();

        if ($ping === null || $now < $ping) {
            return false;
        }

        $this->pinged = $now;

        return true;
    }

    public function failure(): ?Failure
    {
        return $this->failure;
    }

    public function fail(Failure $failure): void
    {
        $this->failure = $failure;
    }

    public function close(Failure $failure, PacketSpace $space, ConnectionClose $frame): void
    {
        $this->failure = $failure;
        $this->close = [$space, $frame];
        $this->closeDue = true;
    }

    public function received(int $now): void
    {
        $this->idleSince = $now;
        $this->replied = true;
        $this->sentSinceReceived = false;
    }

    public function sent(int $now): void
    {
        if (!$this->sentSinceReceived) {
            $this->idleSince = $now;
            $this->sentSinceReceived = true;
        }
    }

    public function ended(int $now): bool
    {
        $deadline = $this->deadline();

        if (!$this->failure instanceof Failure && $deadline !== null && $now >= $deadline) {
            $this->failure = Failures::idle($this->idle(), $this->replied);
        }

        if ($this->closingUntil !== null && $now >= $this->closingUntil) {
            $this->close = null;
        }

        return $this->failure instanceof Failure;
    }

    public function timer(): ?int
    {
        if ($this->failure instanceof Failure) {
            return $this->close === null ? null : $this->closingUntil;
        }

        $times = array_filter([$this->deadline(), $this->ping()], static fn(?int $time): bool => $time !== null);

        return $times === [] ? null : min($times);
    }

    public function answer(int $now): void
    {
        $this->closeDue = $this->closeDue || ($this->close !== null && $now - ($this->lastClose ?? $now) >= self::CLOSE_INTERVAL_NS);
    }

    /**
     * @return array{PacketSpace, ConnectionClose}|null
     */
    public function closing(int $now): ?array
    {
        if (!$this->closeDue || $this->close === null) {
            return null;
        }

        $this->closeDue = false;
        $this->lastClose = $now;
        $this->closingUntil ??= $now + self::PTO_PERIODS * $this->recovery->pto();

        return $this->close;
    }

    public function keepPreviousKeysUntil(int $now): int
    {
        return $now + self::PTO_PERIODS * $this->recovery->pto();
    }

    private function deadline(): ?int
    {
        return $this->idleSince === null || $this->idleTimeoutMs === 0 ? null : $this->idleSince + $this->idle();
    }

    private function ping(): ?int
    {
        return !$this->keepAlive || $this->failure instanceof Failure || $this->idleSince === null || $this->idleTimeoutMs === 0 ? null : max($this->idleSince, $this->pinged ?? 0) + intdiv($this->idle(), 2);
    }

    private function idle(): int
    {
        return max($this->idleTimeoutMs * self::NS_PER_MS, self::PTO_PERIODS * $this->recovery->pto());
    }
}
