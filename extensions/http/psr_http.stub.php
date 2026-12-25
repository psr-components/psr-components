<?php

/** @generate-class-entries */

namespace PsrComponents\Http\Ext\Quic;

/** @var int */
const API_VERSION = 2;

/** @not-serializable */
final class Connection
{
    private function __construct() {}
    public static function connect(string $host, int $port, string $serverName, array $alpn, array $parameters): Connection {}
    /** @return resource */
    public function socket() {}
    public function nextTimer(): ?float {}
    public function process(): void {}
    public function established(): bool {}
    public function answered(): bool {}
    public function alpn(): string {}
    public function openBidirectional(): ?int {}
    public function availableBidirectional(): int {}
    public function openUnidirectional(): ?int {}
    public function write(int $stream, string $bytes, bool $fin = false): int {}
    public function writable(int $stream): int {}
    public function read(int $stream): string {}
    public function finished(int $stream): bool {}
    /** @return list<int> */
    public function incoming(): array {}
    public function resetReceived(int $stream): ?int {}
    public function resetFinalSize(int $stream): ?int {}
    public function stopReceived(int $stream): ?int {}
    public function reset(int $stream, int $code): void {}
    public function stop(int $stream, int $code): void {}
    public function keepAlive(bool $on): void {}
    public function close(int $code, string $reason = ''): void {}
    public function closed(): bool {}
    /** @return list<string>|null */
    public function pendingCertificates(): ?array {}
    public function verdict(?int $alert, string $message = ''): void {}
}

final class Exception extends \RuntimeException
{
    public const int RESOLVE = 1;
    public const int CONNECT = 2;
    public const int REFUSED = 3;
    public const int UNREACHABLE = 4;
    public const int VERSION_NEGOTIATION = 5;
    public const int HANDSHAKE = 6;
    public const int PROTOCOL = 7;
    public const int PEER_CLOSED = 8;
    public const int CLOSED = 9;
    public const int IDLE = 10;
    public const int STATELESS_RESET = 11;
    public readonly int $event;
    public readonly ?int $error;
    public readonly bool $application;
    public readonly string $reason;
    public readonly ?int $alert;
    public readonly ?int $nanoseconds;
}
