<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use PsrComponents\Http\Client\NetworkFailure;

final class Connection
{
    public bool $reusable = true;

    public bool $wrote = false;

    public bool $received = false;

    private int $idleSince = 0;

    private bool $open = true;

    /** @param resource $socket */
    public function __construct(public readonly string $origin, private $socket, private readonly Loop $loop) {}

    public function write(string $bytes, Deadline $deadline): void
    {
        while ($bytes !== '') {
            [$written] = Quietly::run(fn(): int|false => fwrite($this->socket, $bytes));

            if ($written === false) {
                $this->reusable = false;

                throw new Failure(NetworkFailure::Closed, 'the server closed the connection while the request was being sent');
            }

            if ($written === 0) {
                $this->loop->writable($this->socket, $deadline);

                continue;
            }

            $this->wrote = true;
            $bytes = substr($bytes, $written);
        }
    }

    public function read(Deadline $deadline): string
    {
        while (true) {
            [$data] = Quietly::run(fn(): string|false => fread($this->socket, 65_536));

            if ($data !== false && $data !== '') {
                $this->received = true;

                return $data;
            }

            if ($data === false || feof($this->socket)) {
                $this->reusable = false;

                return '';
            }

            $this->loop->readable($this->socket, $deadline);
        }
    }

    public function idle(): void
    {
        $this->idleSince = hrtime(true);
        $this->wrote = false;
        $this->received = false;
    }

    public function idleFor(): float
    {
        return (float) (hrtime(true) - $this->idleSince) / 1e9;
    }

    public function alive(): bool
    {
        [$data] = Quietly::run(fn(): string|false => fread($this->socket, 1));

        return $data === '' && !feof($this->socket);
    }

    public function close(): void
    {
        $this->reusable = false;

        if ($this->open) {
            $this->open = false;
            $socket = $this->socket;
            fclose($socket);
        }
    }
}
