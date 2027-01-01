<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

/** @internal */
interface Operations extends Duplex
{
    public function connect(Strand $strand, Endpoint $to, ?int $until): ?Socket;

    public function listen(Endpoint $at, int $backlog, bool $reusePort): Socket;

    public function accept(Strand $strand, Socket $listener, ?int $until): ?Socket;

    public function peek(Strand $strand, Socket $socket, int $length, ?int $until): ?string;

    public function bind(Endpoint $at, bool $reusePort): Socket;

    public function send(Strand $strand, Socket $socket, string $datagram, ?Endpoint $to, ?int $until): bool;

    /** @param int<1, 65535> $limit */
    public function receive(Strand $strand, Socket $socket, int $limit, ?int $until, ?Queue $or): ?string;

    /**
     * @param int<1, 65535> $limit
     * @return array{string, string}|null
     */
    public function receiveFrom(Strand $strand, Socket $socket, int $limit, ?int $until, ?Queue $or): ?array;
}
