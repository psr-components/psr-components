<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use LogicException;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Net\Connection as NetConnection;
use PsrComponents\Async\Net\TlsInfo;
use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\NetworkFailure;

/**
 * @internal
 */
final class Connection
{
    private const int OWED = 16_384;

    public bool $reusable = true;

    public bool $wrote = false;

    public bool $received = false;

    public ?Multiplexed $session = null;

    public private(set) int $idleSince = 0;

    public private(set) int $uncounted = 0;

    public readonly Condition $kick;

    public readonly Budget $budget;

    public readonly ?QuicConnection $quic;

    private readonly ?NetConnection $tcp;

    private readonly bool $secure;

    private bool $open = true;

    public function __construct(public readonly string $origin, NetConnection|QuicConnection $transport, public readonly string $protocol = '1.1')
    {
        $this->kick = new Condition();
        $this->budget = new Budget();

        if ($transport instanceof QuicConnection) {
            $this->quic = $transport;
            $this->tcp = null;
            $this->secure = false;
        } else {
            $this->quic = null;
            $this->tcp = $transport;
            $this->secure = $transport->tls instanceof TlsInfo;
        }
    }

    public function shared(): bool
    {
        return $this->protocol === '2' || $this->protocol === '3';
    }

    public function write(string $bytes, Deadline $deadline): void
    {
        $tcp = $this->tcp();
        $this->budget->pace();

        try {
            $tcp->write($bytes, $deadline->remaining());
        } catch (TimedOut $e) {
            $this->reusable = false;
            $this->wrote = true;

            throw new Failure(NetworkFailure::Timeout, 'the timeout passed', previous: $e);
        } catch (ConnectionLost $e) {
            $this->reusable = false;

            throw new Failure(NetworkFailure::Closed, 'the server closed the connection while the request was being sent', previous: $e);
        } catch (SocketClosed $e) {
            $this->reusable = false;

            throw new Failure(NetworkFailure::Closed, 'the connection was closed while the request was being sent', previous: $e);
        }

        $this->wrote = true;
        $this->budget->moved += strlen($bytes);
    }

    public function drain(string &$bytes): void
    {
        $tcp = $this->tcp();

        try {
            while ($bytes !== '') {
                $length = strlen($bytes);
                $this->handing($length);
                $taken = $tcp->writeSome($bytes, 0);
                $this->counted($bytes, $length, $taken);

                if ($taken === 0) {
                    return;
                }
            }
        } catch (ConnectionLost|SocketClosed $error) {
            throw $this->unsent($error);
        }
    }

    public function writeSome(string &$bytes, Deadline $deadline): void
    {
        $tcp = $this->tcp();
        $this->budget->pace();
        $length = strlen($bytes);
        $this->handing($length);

        try {
            $taken = $tcp->writeSome($bytes, $deadline->remaining());
        } catch (ConnectionLost|SocketClosed $error) {
            throw $this->unsent($error);
        }

        $this->counted($bytes, $length, $taken);

        if ($taken === 0) {
            throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
        }
    }

    public function read(Deadline $deadline): string
    {
        $tcp = $this->tcp();
        $this->budget->pace();

        if ($deadline->passed()) {
            throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
        }

        try {
            $data = $tcp->read(65_536, $deadline->remaining());
        } catch (ConnectionLost $e) {
            $this->reusable = false;

            throw new Failure(NetworkFailure::Closed, 'the server reset the connection before the response was complete', previous: $e);
        } catch (SocketClosed $e) {
            $this->reusable = false;

            throw new Failure(NetworkFailure::Closed, 'the connection was closed while the request waited on it', previous: $e);
        }

        if ($data === null) {
            throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
        }

        if ($data === '') {
            $this->reusable = false;

            return '';
        }

        $this->received = true;
        $this->budget->moved += strlen($data);

        return $data;
    }

    public function available(): ?string
    {
        $tcp = $this->tcp();

        try {
            $data = $tcp->read(65_536, 0);
        } catch (ConnectionLost) {
            $data = '';
        } catch (SocketClosed $e) {
            throw new Failure(NetworkFailure::Closed, 'the connection was closed while the request waited on it', previous: $e);
        }

        return match ($data) {
            null => '',
            '' => $this->ended(),
            default => $data,
        };
    }

    public function idle(): void
    {
        $this->idleSince = hrtime(true);
        $this->budget->rest();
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

        try {
            return $this->tcp()->read(1, 0) === null;
        } catch (ConnectionLost|SocketClosed) {
            return false;
        }
    }

    public function close(): void
    {
        $this->kick->wakeAll();
        $this->reusable = false;

        if (!$this->open) {
            return;
        }

        $this->open = false;

        if ($this->quic instanceof QuicConnection) {
            $this->quic->close(ErrorCode::NoError->value);

            return;
        }

        $this->tcp?->close();
    }

    private function ended(): null
    {
        $this->reusable = false;

        return null;
    }

    private function tcp(): NetConnection
    {
        return $this->tcp ?? throw new LogicException('An HTTP/3 connection carries no TCP stream: its session reads and writes through QUIC.');
    }

    private function took(string &$bytes, int $taken): void
    {
        $this->wrote = true;
        $this->budget->moved += $taken;
        $bytes = $taken === strlen($bytes) ? '' : substr($bytes, $taken);
    }

    private function handing(int $length): void
    {
        $this->uncounted = $this->secure ? min(self::OWED, $length) : 0;
    }

    private function counted(string &$bytes, int $length, int $taken): void
    {
        if ($taken > 0) {
            $this->took($bytes, $taken);
        }

        $this->uncounted = $this->secure ? min(self::OWED, $length - $taken) : 0;
    }

    private function unsent(ConnectionLost|SocketClosed $error): Failure
    {
        $this->reusable = false;

        if ($error instanceof SocketClosed) {
            return new Failure(NetworkFailure::Closed, 'the connection was closed while the request was being sent', previous: $error);
        }

        return new Failure(NetworkFailure::Closed, 'the server closed the connection while the request was being sent', previous: $error);
    }
}
