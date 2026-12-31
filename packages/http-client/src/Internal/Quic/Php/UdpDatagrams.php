<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use Override;
use PsrComponents\Async\Condition;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Quietly;
use PsrComponents\Http\Client\Internal\Io\Ready;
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
    private function __construct(private readonly mixed $socket, private readonly string $address, private readonly int $port) {}

    public static function open(string $address, int $port): self
    {
        $undialable = Failures::undialable($address, $port);

        if ($undialable instanceof Failure) {
            throw $undialable;
        }

        $target = str_contains($address, ':') ? '[' . $address . ']' : $address;
        [$socket, $warning] = Quietly::run(static fn(): mixed => stream_socket_client('udp://' . $target . ':' . $port));

        if (!\is_resource($socket)) {
            throw new Failure(NetworkFailure::Connect, str_replace('stream_socket_client(): ', '', (string) $warning));
        }

        stream_set_blocking($socket, false);

        return new self($socket, $address, $port);
    }

    #[Override]
    public function send(string $datagram): void
    {
        if (!\is_resource($this->socket)) {
            throw Failures::socketClosed();
        }

        [, $warning] = Quietly::run(fn(): int|false => stream_socket_sendto($this->socket, $datagram));

        if (str_contains((string) $warning, 'refused')) {
            throw Failures::refused($this->port, $this->address);
        }
    }

    #[Override]
    public function receive(float $seconds = 0.0, ?Condition $kick = null): ?string
    {
        $socket = $this->opened();

        if ($seconds > 0.0) {
            Ready::readable($socket, $seconds, $kick);
            $socket = $this->opened();
        }

        $read = [$socket];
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

        $datagram = stream_socket_recvfrom($socket, self::MAX_DATAGRAM);

        if ($datagram === false) {
            throw Failures::refused($this->port, $this->address);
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

    /** @return resource */
    private function opened(): mixed
    {
        $socket = $this->socket;

        return \is_resource($socket) ? $socket : throw Failures::socketClosed();
    }
}
