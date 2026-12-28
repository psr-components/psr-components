<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use PsrComponents\Async\Condition;
use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\NetworkFailure;

/**
 * @internal
 */
final class Connection
{
    public bool $reusable = true;

    public bool $wrote = false;

    public bool $received = false;

    public ?Multiplexed $session = null;

    public private(set) int $idleSince = 0;

    public readonly Condition $closing;

    public readonly Budget $budget;

    private bool $open = true;

    /** @param resource $socket */
    public function __construct(public readonly string $origin, private $socket, public readonly string $protocol = '1.1', public readonly ?QuicConnection $quic = null)
    {
        $this->closing = new Condition();
        $this->budget = new Budget();
    }

    public function shared(): bool
    {
        return $this->protocol === '2' || $this->protocol === '3';
    }

    public function write(string $bytes, Deadline $deadline): void
    {
        while (true) {
            $this->drain($bytes, true);

            if ($bytes === '') {
                return;
            }

            $this->writable($deadline);
        }
    }

    public function drain(string &$bytes, bool $paced = false): void
    {
        $this->sending();

        while ($bytes !== '') {
            if ($paced && $this->budget->pace()) {
                $this->sending();
            }

            [$written] = Quietly::run(fn(): int|false => fwrite($this->socket, $bytes));

            if ($written === false) {
                $this->reusable = false;

                throw new Failure(NetworkFailure::Closed, 'the server closed the connection while the request was being sent');
            }

            if ($written === 0) {
                return;
            }

            $this->wrote = true;
            $this->budget->moved += $written;
            $bytes = substr($bytes, $written);
        }
    }

    public function writable(Deadline $deadline): void
    {
        $this->settled(Ready::writable($this->socket, $deadline->remaining(), $this->shared() ? $this->closing : null));
    }

    public function read(Deadline $deadline, bool $waitFirst = false): string
    {
        $this->budget->pace();

        if (!$this->open) {
            throw new Failure(NetworkFailure::Closed, 'the connection was closed while the request waited on it');
        }

        if ($deadline->passed()) {
            throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
        }

        if ($waitFirst) {
            $this->settled(Ready::readable($this->socket, $deadline->remaining(), $this->shared() ? $this->closing : null));
        }

        while (true) {
            [$data] = Quietly::run(fn(): string|false => fread($this->socket, 65_536));

            if ($data !== false && $data !== '') {
                $this->received = true;
                $this->budget->moved += strlen($data);

                return $data;
            }

            if ($data === false || feof($this->socket)) {
                $this->reusable = false;

                return '';
            }

            $this->settled(Ready::readable($this->socket, $deadline->remaining(), $this->shared() ? $this->closing : null));
        }
    }

    public function available(): ?string
    {
        if (!$this->open) {
            throw new Failure(NetworkFailure::Closed, 'the connection was closed while the request waited on it');
        }

        [$data] = Quietly::run(fn(): string|false => fread($this->socket, 65_536));

        if ($data === false || ($data === '' && feof($this->socket))) {
            $this->reusable = false;

            return null;
        }

        return $data;
    }

    public function idle(): void
    {
        $this->idleSince = hrtime(true);
        $this->budget->moved = 0;
        $this->budget->stored = 0;
        $this->wrote = false;
        $this->received = false;
    }

    public function idleFor(): float
    {
        return (float) (hrtime(true) - $this->idleSince) / 1e9;
    }

    public function alive(): bool
    {
        if ($this->session instanceof Multiplexed) {
            return $this->session->alive();
        }

        [$data] = Quietly::run(fn(): string|false => fread($this->socket, 1));

        return $data === '' && !feof($this->socket);
    }

    public function close(): void
    {
        $this->closing->wakeAll();
        $this->reusable = false;

        if ($this->open) {
            $this->open = false;

            if ($this->quic instanceof QuicConnection) {
                $this->quic->close(ErrorCode::NoError->value);

                return;
            }

            $socket = $this->socket;
            fclose($socket);
        }
    }

    private function sending(): void
    {
        if (!$this->open) {
            throw new Failure(NetworkFailure::Closed, 'the connection was closed while the request was being sent');
        }
    }

    private function settled(bool $ready): void
    {
        $this->budget->moved = 0;
        $this->budget->stored = 0;

        if ($ready) {
            return;
        }

        throw $this->open ? new Failure(NetworkFailure::Timeout, 'the timeout passed') : new Failure(NetworkFailure::Closed, 'the connection was closed while the request waited on it');
    }
}
