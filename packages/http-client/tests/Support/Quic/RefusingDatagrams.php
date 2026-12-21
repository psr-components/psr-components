<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use Override;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Php\Datagrams;
use PsrComponents\Http\Client\NetworkFailure;

final class RefusingDatagrams implements Datagrams
{
    public bool $refusing = false;

    public int $refused = 0;

    public int $failingReceives = 0;

    public int $failedReceives = 0;

    public function __construct(private readonly Datagrams $inner) {}

    #[Override]
    public function socket()
    {
        return $this->inner->socket();
    }

    #[Override]
    public function send(string $datagram): void
    {
        if ($this->refusing) {
            ++$this->refused;

            throw new Failure(NetworkFailure::Connect, 'nothing answered on UDP port 0; set http3: Http3::Off if UDP is blocked');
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
        if ($this->failingReceives > 0) {
            --$this->failingReceives;
            ++$this->failedReceives;

            throw new Failure(NetworkFailure::Connect, 'nothing answered on UDP port 0; set http3: Http3::Off if UDP is blocked');
        }

        return $this->inner->receive();
    }
}
