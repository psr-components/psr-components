<?php

declare(strict_types=1);

namespace PsrComponents\Async\Net;

use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Operations;
use PsrComponents\Async\Internal\Options;
use PsrComponents\Async\Internal\Socket;
use PsrComponents\Async\Internal\Strand;

final readonly class Listener
{
    public string $local;

    public ?int $port;

    /** @internal */
    public function __construct(private Socket $socket, private Operations $via)
    {
        $this->local = $socket->local;
        $this->port = $socket->path === null ? (int) substr((string) strrchr($socket->local, ':'), 1) : null;
    }

    public function accept(float|int|null $timeout = null): ?Connection
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(fn(): ?Connection => $this->accept($timeout));
        }

        $socket = $this->socket;
        $until = Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout));

        if (!$socket->begin($strand, false, $until)) {
            return null;
        }

        try {
            $accepted = $this->via->accept($strand, $socket, $until);
        } finally {
            $socket->end(false);
        }

        return $accepted instanceof Socket ? new Connection($accepted) : null;
    }

    public function close(): void
    {
        $this->socket->close();
    }
}
