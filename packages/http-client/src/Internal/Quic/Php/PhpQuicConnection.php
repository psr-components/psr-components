<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use Closure;
use Override;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
use PsrComponents\Http\Client\Tls;

/**
 * @internal
 */
final class PhpQuicConnection implements QuicConnection
{
    private const int CONNECTION_ID_LENGTH = 8;

    private ?Failure $failure = null;

    private function __construct(private readonly Core $core, private readonly Datagrams $datagrams) {}

    /**
     * @param list<string> $alpn
     * @param (Closure(string, int): Datagrams)|null $datagrams
     */
    public static function connect(string $host, int $port, Tls $tls, array $alpn, ?Closure $datagrams = null): self
    {
        $transport = ($datagrams ?? UdpDatagrams::open(...))($host, $port);
        $scid = random_bytes(self::CONNECTION_ID_LENGTH);
        $local = TransportParameters::client($scid);
        $handshake = new ClientHandshake(trim($host, '[]'), $alpn, $local->encode(), new CertificateValidator($tls), Capabilities::detect());
        $connection = new self(new Core($handshake, $local, random_bytes(self::CONNECTION_ID_LENGTH), $scid), $transport);
        $connection->flush();

        return $connection;
    }

    #[Override]
    public function socket()
    {
        return $this->datagrams->socket();
    }

    #[Override]
    public function nextTimer(): ?float
    {
        $timer = $this->live()->timer();

        return $timer === null ? null : (float) max(0, $timer - hrtime(true)) / 1e9;
    }

    #[Override]
    public function process(): void
    {
        $core = $this->live();
        $now = hrtime(true);

        try {
            while (($datagram = $this->datagrams->receive()) !== null) {
                $core->receive($datagram, $now);
            }
        } catch (Failure $failure) {
            throw $this->failure = $failure;
        }

        $timer = $core->timer();

        if ($timer !== null && $timer <= $now) {
            $core->expire($now);
        }

        $this->flush();
        $this->live();
    }

    #[Override]
    public function established(): bool
    {
        return $this->live()->established();
    }

    #[Override]
    public function alpn(): string
    {
        return $this->live()->alpn();
    }

    #[Override]
    public function openBidirectional(): ?int
    {
        return $this->flushed($this->live()->openBidirectional());
    }

    #[Override]
    public function openUnidirectional(): ?int
    {
        return $this->flushed($this->live()->openUnidirectional());
    }

    #[Override]
    public function write(int $stream, string $bytes, bool $fin = false): int
    {
        return $this->flushed($this->live()->write($stream, $bytes, $fin));
    }

    #[Override]
    public function writable(int $stream): int
    {
        return $this->live()->writable($stream);
    }

    #[Override]
    public function read(int $stream): string
    {
        return $this->flushed($this->live()->read($stream));
    }

    #[Override]
    public function finished(int $stream): bool
    {
        return $this->live()->finished($stream);
    }

    #[Override]
    public function incoming(): array
    {
        return $this->live()->incoming();
    }

    #[Override]
    public function resetReceived(int $stream): ?int
    {
        return $this->live()->resetReceived($stream);
    }

    #[Override]
    public function stopReceived(int $stream): ?int
    {
        return $this->live()->stopReceived($stream);
    }

    #[Override]
    public function reset(int $stream, int $code): void
    {
        $this->live()->reset($stream, $code);
        $this->flush();
    }

    #[Override]
    public function stop(int $stream, int $code): void
    {
        $this->live()->stop($stream, $code);
        $this->flush();
    }

    #[Override]
    public function close(int $code, string $reason = ''): void
    {
        $this->live()->close($code, $reason);
        $this->flush();
    }

    #[Override]
    public function closed(): bool
    {
        return ($this->failure ?? $this->core->failure()) instanceof Failure;
    }

    private function live(): Core
    {
        $failure = $this->failure ?? $this->core->failure();

        if ($failure instanceof Failure) {
            throw $failure;
        }

        return $this->core;
    }

    /**
     * @template T
     *
     * @param T $result
     *
     * @return T
     */
    private function flushed(mixed $result): mixed
    {
        $this->flush();

        return $result;
    }

    private function flush(): void
    {
        $now = hrtime(true);

        while (($datagram = $this->core->transmit($now)) !== null) {
            $this->datagrams->send($datagram);
        }
    }
}
