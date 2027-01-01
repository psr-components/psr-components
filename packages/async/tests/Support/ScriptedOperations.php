<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use Override;
use PsrComponents\Async\Internal\Endpoint;
use PsrComponents\Async\Internal\Operations;
use PsrComponents\Async\Internal\Queue;
use PsrComponents\Async\Internal\Socket;
use PsrComponents\Async\Internal\Strand;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Net\TlsInfo;
use PsrComponents\Async\Net\TlsServer;

final class ScriptedOperations implements Operations
{
    /** @var list<string> */
    public array $dialled = [];

    /** @var (Closure(string): void)|null */
    public ?Closure $sending = null;

    /** @var (Closure(Socket, string, int): int)|null */
    public ?Closure $writing = null;

    /** @param array<string, Closure(Strand, Endpoint, ?int, Operations): ?Socket> $script */
    public function __construct(private readonly Operations $inner, private readonly array $script) {}

    #[Override]
    public function connect(Strand $strand, Endpoint $to, ?int $until): ?Socket
    {
        $this->dialled[] = $to->address;
        $scripted = $this->script[$to->address] ?? null;

        return $scripted === null ? $this->inner->connect($strand, $to, $until) : $scripted($strand, $to, $until, $this->inner);
    }

    #[Override]
    public function listen(Endpoint $at, int $backlog, bool $reusePort): Socket
    {
        return $this->inner->listen($at, $backlog, $reusePort);
    }

    #[Override]
    public function accept(Strand $strand, Socket $listener, ?int $until): ?Socket
    {
        return $this->inner->accept($strand, $listener, $until);
    }

    #[Override]
    public function peek(Strand $strand, Socket $socket, int $length, ?int $until): ?string
    {
        return $this->inner->peek($strand, $socket, $length, $until);
    }

    #[Override]
    public function bind(Endpoint $at, bool $reusePort): Socket
    {
        return $this->inner->bind($at, $reusePort);
    }

    #[Override]
    public function send(Strand $strand, Socket $socket, string $datagram, ?Endpoint $to, ?int $until): bool
    {
        if ($this->sending instanceof Closure) {
            ($this->sending)($datagram);
        }

        return $this->inner->send($strand, $socket, $datagram, $to, $until);
    }

    #[Override]
    public function receive(Strand $strand, Socket $socket, int $limit, ?int $until, ?Queue $or): ?string
    {
        return $this->inner->receive($strand, $socket, $limit, $until, $or);
    }

    #[Override]
    public function receiveFrom(Strand $strand, Socket $socket, int $limit, ?int $until, ?Queue $or): ?array
    {
        return $this->inner->receiveFrom($strand, $socket, $limit, $until, $or);
    }

    #[Override]
    public function read(Strand $strand, Socket $socket, int $limit, ?int $until): ?string
    {
        return $this->inner->read($strand, $socket, $limit, $until);
    }

    #[Override]
    public function write(Strand $strand, Socket $socket, string $bytes, int $offset, ?int $until): int
    {
        if ($this->writing instanceof Closure) {
            return ($this->writing)($socket, $bytes, $offset);
        }

        return $this->inner->write($strand, $socket, $bytes, $offset, $until);
    }

    #[Override]
    public function handshake(Strand $strand, Socket $socket, TlsClient|TlsServer $tls, ?int $until): ?TlsInfo
    {
        return $this->inner->handshake($strand, $socket, $tls, $until);
    }

    #[Override]
    public function close(Socket $socket): void
    {
        $this->inner->close($socket);
    }
}
