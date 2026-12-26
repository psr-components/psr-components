<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use Override;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Quietly;
use PsrComponents\Http\Client\Internal\Quic\Failures;
use PsrComponents\Http\Client\NetworkFailure;

/**
 * @internal
 */
final class UdpDatagrams implements Datagrams
{
    private const int MAX_DATAGRAM = 65_527;

    private bool $closed = false;

    /** @param resource|closed-resource $socket */
    private function __construct(private readonly mixed $socket, private readonly int $port) {}

    public static function open(string $host, int $port): self
    {
        $undialable = Failures::undialable($host, $port);

        if ($undialable instanceof Failure) {
            throw $undialable;
        }

        [$socket, $warning] = Quietly::run(static fn(): mixed => stream_socket_client('udp://' . $host . ':' . $port));

        if (!\is_resource($socket)) {
            $detail = (string) $warning;
            $resolve = str_contains($detail, 'getaddrinfo') || str_contains($detail, 'php_network_getaddresses');

            throw new Failure($resolve ? NetworkFailure::Resolve : NetworkFailure::Connect, str_replace('stream_socket_client(): ', '', $detail));
        }

        stream_set_blocking($socket, false);

        return new self($socket, $port);
    }

    #[Override]
    public function socket()
    {
        /** @var resource $socket */
        $socket = $this->socket;

        return $socket;
    }

    #[Override]
    public function send(string $datagram): void
    {
        if (!\is_resource($this->socket)) {
            throw Failures::socketClosed();
        }

        [, $warning] = Quietly::run(fn(): int|false => stream_socket_sendto($this->socket, $datagram));

        if (str_contains((string) $warning, 'refused')) {
            throw Failures::refused($this->port);
        }
    }

    #[Override]
    public function receive(): ?string
    {
        if (!\is_resource($this->socket)) {
            throw Failures::socketClosed();
        }

        $read = [$this->socket];
        $write = null;
        $except = null;
        [$ready, $warning] = Quietly::run(static function () use (&$read, &$write, &$except): int|false {
            return stream_select($read, $write, $except, 0);
        });

        if ($ready === false && str_contains((string) $warning, 'FD_SETSIZE')) {
            throw Failures::descriptorLimit();
        }

        if ($ready !== 1) {
            return null;
        }

        $datagram = stream_socket_recvfrom($this->socket, self::MAX_DATAGRAM);

        if ($datagram === false) {
            throw Failures::refused($this->port);
        }

        return $datagram;
    }

    #[Override]
    public function close(): void
    {
        if (!$this->closed) {
            $this->closed = true;
            $socket = $this->socket;

            if (\is_resource($socket)) {
                fclose($socket);
            }
        }
    }
}
