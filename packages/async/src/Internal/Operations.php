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
}
