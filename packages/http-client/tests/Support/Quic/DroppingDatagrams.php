<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use Override;
use PsrComponents\Async\Condition;
use PsrComponents\Http\Client\Internal\Quic\Php\Datagrams;

final class DroppingDatagrams implements Datagrams
{
    public int $drop = 0;

    public int $dropped = 0;

    public function __construct(private readonly Datagrams $inner) {}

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
    public function receive(float $seconds = 0.0, ?Condition $kick = null): ?string
    {
        return $this->inner->receive($seconds, $kick);
    }
}
