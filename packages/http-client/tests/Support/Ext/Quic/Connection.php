<?php

declare(strict_types=1);

namespace PsrComponents\Http\Ext\Quic;

use Closure;
use LogicException;
use Throwable;

final class Connection
{
    public static ?Closure $connecting = null;

    /** @var list<array{string, list<mixed>}> */
    public array $calls = [];

    /** @param array<string, list<mixed>> $returns */
    private function __construct(private array $returns) {}

    /** @param array<string, list<mixed>> $returns */
    public static function scripted(array $returns): self
    {
        return new self($returns);
    }

    public static function connect(string $host, int $port, string $serverName, array $alpn, array $parameters): self
    {
        return (self::$connecting ?? throw new LogicException('Set Connection::$connecting before connecting.'))($host, $port, $serverName, $alpn, $parameters);
    }

    public function socket()
    {
        return $this->play(__FUNCTION__, func_get_args()) ?? STDERR;
    }

    public function nextTimer(): ?float
    {
        return $this->play(__FUNCTION__, func_get_args());
    }

    public function process(): void
    {
        $this->play(__FUNCTION__, func_get_args());
    }

    public function established(): bool
    {
        return $this->play(__FUNCTION__, func_get_args()) ?? false;
    }

    public function answered(): bool
    {
        return $this->play(__FUNCTION__, func_get_args()) ?? false;
    }

    public function alpn(): string
    {
        return $this->play(__FUNCTION__, func_get_args()) ?? '';
    }

    public function openBidirectional(): ?int
    {
        return $this->play(__FUNCTION__, func_get_args());
    }

    public function availableBidirectional(): int
    {
        return $this->play(__FUNCTION__, func_get_args()) ?? 0;
    }

    public function openUnidirectional(): ?int
    {
        return $this->play(__FUNCTION__, func_get_args());
    }

    public function write(int $stream, string $bytes, bool $fin = false): int
    {
        return $this->play(__FUNCTION__, func_get_args()) ?? 0;
    }

    public function writable(int $stream): int
    {
        return $this->play(__FUNCTION__, func_get_args()) ?? 0;
    }

    public function read(int $stream): string
    {
        return $this->play(__FUNCTION__, func_get_args()) ?? '';
    }

    public function finished(int $stream): bool
    {
        return $this->play(__FUNCTION__, func_get_args()) ?? false;
    }

    public function incoming(): array
    {
        return $this->play(__FUNCTION__, func_get_args()) ?? [];
    }

    public function resetReceived(int $stream): ?int
    {
        return $this->play(__FUNCTION__, func_get_args());
    }

    public function resetFinalSize(int $stream): ?int
    {
        return $this->play(__FUNCTION__, func_get_args());
    }

    public function stopReceived(int $stream): ?int
    {
        return $this->play(__FUNCTION__, func_get_args());
    }

    public function reset(int $stream, int $code): void
    {
        $this->play(__FUNCTION__, func_get_args());
    }

    public function stop(int $stream, int $code): void
    {
        $this->play(__FUNCTION__, func_get_args());
    }

    public function keepAlive(bool $on): void
    {
        $this->play(__FUNCTION__, func_get_args());
    }

    public function close(int $code, string $reason = ''): void
    {
        $this->play(__FUNCTION__, func_get_args());
    }

    public function closed(): bool
    {
        return $this->play(__FUNCTION__, func_get_args()) ?? false;
    }

    public function pendingCertificates(): ?array
    {
        return $this->play(__FUNCTION__, func_get_args());
    }

    public function verdict(?int $alert, string $message = ''): void
    {
        $this->play(__FUNCTION__, func_get_args());
    }

    /** @param list<mixed> $arguments */
    private function play(string $method, array $arguments): mixed
    {
        $this->calls[] = [$method, $arguments];
        $list = $this->returns[$method] ?? [];
        $next = array_shift($list);
        $this->returns[$method] = $list;

        return $next instanceof Throwable ? throw $next : $next;
    }
}
