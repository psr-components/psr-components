<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Override;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\SocketClosed;

/** @internal */
final class StreamOperations implements Operations
{
    private const int CHUNK = 262_144;

    /** @param resource $stream */
    public function adopt(mixed $stream): Socket
    {
        stream_set_blocking($stream, false);
        stream_set_read_buffer($stream, 0);

        return new Socket($this, $stream, (string) stream_socket_get_name($stream, false), (string) stream_socket_get_name($stream, true));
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

            if (feof($stream)) {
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
            $written = @fwrite($stream, $chunk);

            if ($written === false) {
                $socket->lost = true;

                throw new ConnectionLost((string) $socket->remote, detail: Warnings::last('fwrite'));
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
