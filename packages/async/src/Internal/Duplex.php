<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

/** @internal */
interface Duplex
{
    /** @param positive-int $limit */
    public function read(Strand $strand, Socket $socket, int $limit, ?int $until): ?string;

    public function write(Strand $strand, Socket $socket, string $bytes, int $offset, ?int $until): int;

    public function close(Socket $socket): void;
}
