<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic;

use PsrComponents\Async\Condition;

/**
 * @internal
 */
interface QuicConnection
{
    public function wait(float $seconds, ?Condition $kick = null): void;

    public function nextTimer(): ?float;

    public function process(): void;

    public function established(): bool;

    public function answered(): bool;

    public function alpn(): string;

    public function openBidirectional(): ?int;

    public function availableBidirectional(): int;

    public function openUnidirectional(): ?int;

    public function write(int $stream, string $bytes, bool $fin = false): int;

    public function writable(int $stream): int;

    public function read(int $stream): string;

    public function finished(int $stream): bool;

    /** @return list<int> */
    public function incoming(): array;

    public function resetReceived(int $stream): ?int;

    public function resetFinalSize(int $stream): ?int;

    public function stopReceived(int $stream): ?int;

    public function reset(int $stream, int $code): void;

    public function stop(int $stream, int $code): void;

    public function keepAlive(bool $on): void;

    public function close(int $code, string $reason = ''): void;

    public function closed(): bool;
}
