<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Override;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\ListenFailed;
use PsrComponents\Async\Exceptions\SocketClosed;

/** @internal */
final class StreamOperations implements Operations
{
    private const int CHUNK = 262_144;

    private const string UNANSWERED = 'refused or unreachable';

    /** @var resource|null */
    private mixed $nodelay = null;

    public function __construct(private readonly string $family = PHP_OS_FAMILY) {}

    /** @param resource $stream */
    public function adopt(mixed $stream, ?string $path = null): Socket
    {
        stream_set_blocking($stream, false);
        stream_set_read_buffer($stream, 0);
        $socket = new Socket($this, $stream, (string) stream_socket_get_name($stream, false), (string) stream_socket_get_name($stream, true));

        if ($path !== null) {
            $socket->path = $path;
            $socket->maker = (int) getmypid();
        }

        return $socket;
    }

    #[Override]
    public function connect(Strand $strand, Endpoint $to, ?int $until): ?Socket
    {
        $uri = $to->uri();
        $context = $to->kind === Kind::Tcp ? ($this->nodelay ??= stream_context_create(['socket' => ['tcp_nodelay' => true]])) : null;
        [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_client($uri, $code, $message, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $context));

        if (!is_resource($stream)) {
            throw new ConnectFailed($to->port, [$to->address => self::reason($warnings, self::UNANSWERED)]);
        }

        $dialing = new Socket($this, $stream, '', $to->label());

        try {
            $connected = $until === 0 && stream_socket_get_name($stream, true) !== false;

            while (!$connected) {
                if (!$this->wait($strand, $dialing, true, $until)) {
                    return null;
                }

                $connected = stream_socket_get_name($stream, true) !== false;

                if (!$connected && ($until === null || hrtime(true) < $until)) {
                    throw new ConnectFailed($to->port, [$to->address => $this->unanswered($stream)]);
                }
            }

            $dialing->stream = null;

            return $this->adopt($stream);
        } finally {
            $dialing->close();
        }
    }

    #[Override]
    public function listen(Endpoint $at, int $backlog, bool $reusePort): Socket
    {
        if ($at->kind === Kind::Unix && file_exists($at->address)) {
            throw new ListenFailed($at->label(), 'a file is already there; remove it if no server uses it, or choose another path');
        }

        $options = ['backlog' => $backlog];

        if ($at->kind === Kind::Tcp) {
            $options['tcp_nodelay'] = true;

            if (str_contains($at->address, ':')) {
                $options['ipv6_v6only'] = true;
            }
        }

        if ($reusePort) {
            $options['so_reuseport'] = true;
        }

        $uri = $at->uri();
        $context = stream_context_create(['socket' => $options]);
        [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_server($uri, $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context));

        if (!is_resource($stream)) {
            throw new ListenFailed($at->label(), self::reason($warnings, 'the address is in use or cannot be bound'));
        }

        return $this->adopt($stream, $at->kind === Kind::Unix ? $at->address : null);
    }

    #[Override]
    public function accept(Strand $strand, Socket $listener, ?int $until): ?Socket
    {
        if ($until === 0) {
            return $this->take($listener);
        }

        for (;;) {
            if (!$this->wait($strand, $listener, false, $until)) {
                return null;
            }

            $accepted = $this->take($listener);

            if ($accepted instanceof Socket) {
                return $accepted;
            }
        }
    }

    #[Override]
    public function read(Strand $strand, Socket $socket, int $limit, ?int $until): ?string
    {
        /** @var resource $stream */
        $stream = $socket->stream;

        for (;;) {
            $bytes = @fread($stream, $limit);

            if ($bytes === false) {
                $socket->lost = true;

                throw new ConnectionLost((string) $socket->remote, detail: Warnings::last('fread'));
            }

            if ($bytes !== '') {
                return $bytes;
            }

            if ((stream_get_meta_data($stream) + ['eof' => true])['eof']) {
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
        /** @var resource $stream */
        $stream = $socket->stream;
        $chunk = $offset === 0 && strlen($bytes) <= self::CHUNK ? $bytes : substr($bytes, $offset, self::CHUNK);

        for (;;) {
            Warnings::start();

            try {
                $written = fwrite($stream, $chunk);
            } finally {
                $caught = Warnings::stop();
            }

            if ($written === false) {
                $socket->lost = true;

                throw new ConnectionLost((string) $socket->remote, detail: array_pop($caught) ?? '');
            }

            if ($written > 0) {
                return $written;
            }

            if (!$this->wait($strand, $socket, true, $until)) {
                return 0;
            }
        }
    }

    #[Override]
    public function close(Socket $socket): void
    {
        $stream = $socket->stream;

        if (is_resource($stream)) {
            fclose($stream);
        }

        if ($socket->path !== null && $socket->maker === getmypid()) {
            Warnings::collect(static fn(): bool => unlink((string) $socket->path));
        }
    }

    private function take(Socket $listener): ?Socket
    {
        /** @var resource $stream */
        $stream = $listener->stream;
        Warnings::start();

        try {
            $accepted = stream_socket_accept($stream, 0);
        } finally {
            $caught = Warnings::stop();
        }

        if ($accepted !== false) {
            return $this->adopt($accepted);
        }

        $warning = array_pop($caught) ?? '';

        if (Warnings::exhausted($warning)) {
            throw new ListenFailed($listener->local, $warning, accepting: true);
        }

        return null;
    }

    /** @param list<string> $warnings */
    private static function reason(array $warnings, string $otherwise): string
    {
        return preg_match('/\(([^()]+)\)\z/', (string) array_pop($warnings), $match) === 1 ? $match[1] : $otherwise;
    }

    /** @param resource $stream */
    private function unanswered(mixed $stream): string
    {
        if ($this->family !== 'Linux') {
            return self::UNANSWERED;
        }

        [, $caught] = Warnings::collect(static fn(): int|false => fwrite($stream, "\0"));

        return preg_match('/errno=\d+ (.+)\z/', (string) array_pop($caught), $match) === 1 ? $match[1] : self::UNANSWERED;
    }

    private function wait(Strand $strand, Socket $socket, bool $write, ?int $until, ?Queue $or = null): bool
    {
        /** @var resource $stream */
        $stream = $socket->stream;

        if ($until === null) {
            $strand->loop->ready($stream, $write, null, $or);
        } elseif ($until > hrtime(true)) {
            $strand->loop->ready($stream, $write, $until - hrtime(true), $or);
        } else {
            return false;
        }

        if ($socket->closed) {
            throw new SocketClosed();
        }

        return true;
    }
}
