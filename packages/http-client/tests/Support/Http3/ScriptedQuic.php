<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Http3;

use Override;
use PsrComponents\Async\Condition;
use PsrComponents\Http\Client\Internal\Io\Ready;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use RuntimeException;
use Throwable;

final class ScriptedQuic implements QuicConnection
{
    /** @var resource */
    private $socket;

    /** @var resource */
    private $silent;

    /** @var list<string> */
    private readonly array $responses;

    public ?Throwable $closeFails = null;

    private int $nextBidirectional = 0;

    private int $nextUnidirectional = 2;

    private bool $closed = false;

    /** @var array<int, true> */
    private array $answered = [];

    public function __construct(string ...$responses)
    {
        $this->responses = array_values($responses);
        [$this->socket, $this->silent] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('No socket pair for the scripted QUIC connection.');
    }

    #[Override]
    public function wait(float $seconds, ?Condition $kick = null): void
    {
        Ready::readable($this->socket, $seconds, $kick);
    }

    #[Override]
    public function nextTimer(): ?float
    {
        return null;
    }

    #[Override]
    public function process(): void {}

    #[Override]
    public function established(): bool
    {
        return true;
    }

    #[Override]
    public function answered(): bool
    {
        return true;
    }

    #[Override]
    public function alpn(): string
    {
        return 'h3';
    }

    #[Override]
    public function openBidirectional(): ?int
    {
        $id = $this->nextBidirectional;
        $this->nextBidirectional += 4;

        return $id;
    }

    #[Override]
    public function availableBidirectional(): int
    {
        return 100;
    }

    #[Override]
    public function openUnidirectional(): ?int
    {
        $id = $this->nextUnidirectional;
        $this->nextUnidirectional += 4;

        return $id;
    }

    #[Override]
    public function write(int $stream, string $bytes, bool $fin = false): int
    {
        return \strlen($bytes);
    }

    #[Override]
    public function writable(int $stream): int
    {
        return 1 << 20;
    }

    #[Override]
    public function read(int $stream): string
    {
        $response = $stream % 4 === 0 ? $this->responses[intdiv($stream, 4)] ?? '' : '';

        if ($response === '' || isset($this->answered[$stream])) {
            return '';
        }

        $this->answered[$stream] = true;

        return $response;
    }

    #[Override]
    public function finished(int $stream): bool
    {
        return isset($this->answered[$stream]);
    }

    #[Override]
    public function incoming(): array
    {
        return [];
    }

    #[Override]
    public function resetReceived(int $stream): ?int
    {
        return null;
    }

    #[Override]
    public function resetFinalSize(int $stream): ?int
    {
        return null;
    }

    #[Override]
    public function stopReceived(int $stream): ?int
    {
        return null;
    }

    #[Override]
    public function reset(int $stream, int $code): void {}

    #[Override]
    public function stop(int $stream, int $code): void {}

    #[Override]
    public function keepAlive(bool $on): void {}

    #[Override]
    public function close(int $code, string $reason = ''): void
    {
        if ($this->closeFails instanceof Throwable) {
            throw $this->closeFails;
        }

        $this->closed = true;
    }

    #[Override]
    public function closed(): bool
    {
        return $this->closed;
    }
}
