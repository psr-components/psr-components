<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Override;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Net\TlsInfo;
use PsrComponents\Async\Net\TlsServer;

/** @internal */
final class Pipe implements Duplex
{
    private string $buffer = '';

    private bool $finished = false;

    private bool $reset = false;

    private ?Strand $reader = null;

    private ?Strand $writer = null;

    private readonly self $peer;

    private function __construct(private readonly int $capacity, ?self $peer = null)
    {
        $this->peer = $peer ?? new self($capacity, $this);
    }

    /** @return array{Socket, Socket} */
    public static function pair(int $buffer): array
    {
        $a = new self($buffer);

        return [
            new Socket($a, null, 'loopback:a', 'loopback:b', clocked: true),
            new Socket($a->peer, null, 'loopback:b', 'loopback:a', clocked: true),
        ];
    }

    #[Override]
    public function read(Strand $strand, Socket $socket, int $limit, ?int $until): ?string
    {
        for (;;) {
            $buffer = $this->buffer;

            if ($buffer !== '') {
                if (strlen($buffer) <= $limit) {
                    $this->buffer = '';
                } else {
                    $this->buffer = substr($buffer, $limit);
                    $buffer = substr($buffer, 0, $limit);
                }

                self::wake($this->peer->writer);

                return $buffer;
            }

            if ($this->reset) {
                $socket->lost = true;

                throw new ConnectionLost((string) $socket->remote);
            }

            if ($this->finished) {
                $socket->ended = true;

                return '';
            }

            if (!$this->wait($strand, $socket, false, $until)) {
                return null;
            }
        }
    }

    #[Override]
    public function write(Strand $strand, Socket $socket, string $bytes, int $offset, ?int $until): int
    {
        $peer = $this->peer;

        for (;;) {
            if ($this->finished || $this->reset) {
                $socket->gone = true;

                throw new ConnectionLost((string) $socket->remote);
            }

            $room = $this->capacity - strlen($peer->buffer);

            if ($room > 0) {
                $length = strlen($bytes);
                $taken = min($room, $length - $offset, Socket::CHUNK);
                $peer->buffer .= $offset === 0 && $taken === $length ? $bytes : substr($bytes, $offset, $taken);
                self::wake($peer->reader);

                return $taken;
            }

            if (!$this->wait($strand, $socket, true, $until)) {
                return 0;
            }
        }
    }

    #[Override]
    public function handshake(Strand $strand, Socket $socket, TlsClient|TlsServer $tls, ?int $until): ?TlsInfo
    {
        throw new InvalidOption('tls', 'cannot secure a Loopback connection, which never leaves memory; test TLS over Tcp on 127.0.0.1 instead');
    }

    #[Override]
    public function close(Socket $socket): void
    {
        $peer = $this->peer;

        if ($this->buffer === '') {
            $peer->finished = true;
        } else {
            $peer->reset = true;
            $this->buffer = '';
        }

        self::wake($peer->reader);
        self::wake($peer->writer);
    }

    private static function wake(?Strand $strand): void
    {
        if ($strand instanceof Strand) {
            $strand->loop->wake($strand);
        }
    }

    private function wait(Strand $strand, Socket $socket, bool $write, ?int $until): bool
    {
        $loop = $strand->loop;

        if ($until === 0 || ($until !== null && $until <= $loop->now())) {
            return false;
        }

        if ($write) {
            $this->writer = $strand;
        } else {
            $this->reader = $strand;
        }

        try {
            if ($until === null) {
                $loop->park();
            } else {
                $loop->parkUntil(null, $until);
            }
        } finally {
            if ($write) {
                $this->writer = null;
            } else {
                $this->reader = null;
            }
        }

        if ($socket->closed) {
            throw new SocketClosed();
        }

        return true;
    }
}
