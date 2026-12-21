<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use Override;
use PsrComponents\Http\Client\Internal\Quic\Php\Datagrams;

final class DroppingDatagrams implements Datagrams
{
    public int $drop = 0;

    public int $dropped = 0;

    public function __construct(private readonly Datagrams $inner) {}

    #[Override]
    public function socket()
    {
        return $this->inner->socket();
    }

    #[Override]
    public function send(string $datagram): void
    {
        if ($this->drop > 0) {
            --$this->drop;
            ++$this->dropped;

            return;
        }

        $this->inner->send($datagram);
    }

    #[Override]
    public function close(): void
    {
        $this->inner->close();
    }

    #[Override]
    public function receive(): ?string
    {
        return $this->inner->receive();
    }
}
