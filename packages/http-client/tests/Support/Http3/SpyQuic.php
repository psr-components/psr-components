<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Http3;

use Closure;
use PsrComponents\Async\Condition;
use PsrComponents\Http\Client\Internal\Io\Ready;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use Throwable;

final class SpyQuic implements QuicConnection
{
    /** @var list<array{int, string}> */
    public array $closes = [];

    public int $unidirectionalCalls = 0;

    /** @var list<string> */
    public array $calls = [];

    /** @var list<array{int, int}> */
    public array $stops = [];

    public ?Throwable $processFailure = null;

    public ?Throwable $resetFailure = null;

    public ?Throwable $unidirectionalFailure = null;

    /** @var resource|null */
    public $socket = null;

    /** @var (Closure(?float): ?float)|null */
    public ?Closure $timer = null;

    public function __construct(private readonly QuicConnection $inner, private int $refuseUnidirectional = 0) {}

    public function wait(float $seconds, ?Condition $kick = null): void
    {
        if ($this->socket !== null) {
            Ready::readable($this->socket, $seconds, $kick);
        } else {
            $this->inner->wait($seconds, $kick);
        }
    }

    public function nextTimer(): ?float
    {
        $timer = $this->inner->nextTimer();

        return $this->timer instanceof Closure ? ($this->timer)($timer) : $timer;
    }

    public function process(): void
    {
        $this->calls[] = 'process';

        if ($this->processFailure instanceof Throwable) {
            throw $this->processFailure;
        }

        $this->inner->process();
    }

    public function established(): bool
    {
        return $this->inner->established();
    }

    public function answered(): bool
    {
        return $this->inner->answered();
    }

    public function alpn(): string
    {
        return $this->inner->alpn();
    }

    public function openBidirectional(): ?int
    {
        return $this->inner->openBidirectional();
    }

    public function availableBidirectional(): int
    {
        return $this->inner->availableBidirectional();
    }

    public function openUnidirectional(): ?int
    {
        ++$this->unidirectionalCalls;

        if ($this->unidirectionalFailure instanceof Throwable) {
            throw $this->unidirectionalFailure;
        }

        if ($this->refuseUnidirectional > 0) {
            --$this->refuseUnidirectional;

            return null;
        }

        return $this->inner->openUnidirectional();
    }

    public function write(int $stream, string $bytes, bool $fin = false): int
    {
        return $this->inner->write($stream, $bytes, $fin);
    }

    public function writable(int $stream): int
    {
        return $this->inner->writable($stream);
    }

    public function read(int $stream): string
    {
        return $this->inner->read($stream);
    }

    public function finished(int $stream): bool
    {
        return $this->inner->finished($stream);
    }

    public function incoming(): array
    {
        return $this->inner->incoming();
    }

    public function resetReceived(int $stream): ?int
    {
        return $this->inner->resetReceived($stream);
    }

    public function resetFinalSize(int $stream): ?int
    {
        return $this->inner->resetFinalSize($stream);
    }

    public function stopReceived(int $stream): ?int
    {
        return $this->inner->stopReceived($stream);
    }

    public function reset(int $stream, int $code): void
    {
        $this->calls[] = 'reset';

        if ($this->resetFailure instanceof Throwable) {
            throw $this->resetFailure;
        }

        $this->inner->reset($stream, $code);
    }

    public function stop(int $stream, int $code): void
    {
        $this->calls[] = 'stop';
        $this->stops[] = [$stream, $code];
        $this->inner->stop($stream, $code);
    }

    public function keepAlive(bool $on): void
    {
        $this->inner->keepAlive($on);
    }

    public function close(int $code, string $reason = ''): void
    {
        $this->closes[] = [$code, $reason];
        $this->inner->close($code, $reason);
    }

    public function closed(): bool
    {
        return $this->inner->closed();
    }
}
