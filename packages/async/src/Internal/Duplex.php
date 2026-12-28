<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Net\TlsInfo;
use PsrComponents\Async\Net\TlsServer;

/** @internal */
interface Duplex
{
    /** @param positive-int $limit */
    public function read(Strand $strand, Socket $socket, int $limit, ?int $until): ?string;

    public function write(Strand $strand, Socket $socket, string $bytes, int $offset, ?int $until): int;

    public function handshake(Strand $strand, Socket $socket, TlsClient|TlsServer $tls, ?int $until): ?TlsInfo;

    public function close(Socket $socket): void;
}
