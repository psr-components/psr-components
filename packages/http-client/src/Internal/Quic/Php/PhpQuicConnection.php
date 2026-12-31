<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use Closure;
use Override;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Failures;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tls;

/**
 * @internal
 */
final class PhpQuicConnection implements QuicConnection
{
    private const int CONNECTION_ID_LENGTH = 8;

    private const int DATAGRAMS_PER_PROCESS = 64;

    private ?Failure $failure = null;

    private ?string $kept = null;

    private function __construct(private readonly Core $core, private readonly Datagrams $datagrams) {}

    /**
     * @param list<string> $alpn
     * @param (Closure(string, int): Datagrams)|null $datagrams
     * @param (Closure(int): string)|null $applicationError
     */
    public static function connect(string $address, string $host, int $port, Tls $tls, array $alpn, ?Closure $datagrams = null, ?Closure $applicationError = null, ?Interop $interop = null): self
    {
        $undialable = Failures::undialable($address, $port);

        if ($undialable instanceof Failure) {
            throw $undialable;
        }

        $transport = ($datagrams ?? UdpDatagrams::open(...))($address, $port);

        $connected = false;

        try {
            $scid = random_bytes(self::CONNECTION_ID_LENGTH);
            $local = TransportParameters::client($scid);
            $handshake = new ClientHandshake(trim($host, '[]'), $alpn, $local->encode(), new CertificateValidator($tls), Capabilities::detect(), null, null, $interop?->suites, $interop?->keyLog);
            $connection = new self(new Core($handshake, $local, random_bytes(self::CONNECTION_ID_LENGTH), $scid, $interop?->keyUpdateAfter, $applicationError, $interop?->keyUpdateAfter !== null, $interop?->integrityLimit), $transport);
            $connection->flush();
            $connected = true;
        } finally {
            if (!$connected) {
                $transport->close();
            }
        }

        return $connection;
    }

    #[Override]
    public function wait(float $seconds, ?Condition $kick = null): void
    {
        if ($this->kept !== null) {
            return;
        }

        if ($seconds <= 0.0) {
            Task::pass();

            return;
        }

        try {
            $this->kept = $this->datagrams->receive($seconds, $kick);
        } catch (Failure $unreachable) {
            $this->unreachable($unreachable);
        }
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

        for ($handled = 0; $handled < self::DATAGRAMS_PER_PROCESS; ++$handled) {
            try {
                $datagram = $this->next();
            } catch (Failure $unreachable) {
                $this->unreachable($unreachable);
                $this->live();

                continue;
            }

            if ($datagram === null) {
                break;
            }

            $core->receive($datagram, $now);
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
    public function answered(): bool
    {
        return $this->core->answered();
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
    public function availableBidirectional(): int
    {
        return $this->live()->availableBidirectional();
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
        $bytes = $this->receiving()->read($stream);
        $this->flush();

        return $bytes;
    }

    #[Override]
    public function finished(int $stream): bool
    {
        return $this->receiving()->finished($stream);
    }

    #[Override]
    public function incoming(): array
    {
        return $this->receiving()->incoming();
    }

    #[Override]
    public function resetReceived(int $stream): ?int
    {
        return $this->receiving()->resetReceived($stream);
    }

    #[Override]
    public function resetFinalSize(int $stream): ?int
    {
        return $this->receiving()->resetFinalSize($stream);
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
        $this->flushed(null);
    }

    #[Override]
    public function stop(int $stream, int $code): void
    {
        $this->live()->stop($stream, $code);
        $this->flushed(null);
    }

    #[Override]
    public function keepAlive(bool $on): void
    {
        $this->core->keepAlive($on);
    }

    #[Override]
    public function close(int $code, string $reason = ''): void
    {
        if (!$this->closed()) {
            $this->core->close($code, $reason);
            $this->flush();
        }

        $this->kept = null;
        $this->datagrams->close();
    }

    #[Override]
    public function closed(): bool
    {
        return ($this->failure ?? $this->core->failure()) instanceof Failure;
    }

    private function next(): ?string
    {
        $datagram = $this->kept ?? $this->datagrams->receive();
        $this->kept = null;

        return $datagram;
    }

    private function receiving(): Core
    {
        if ($this->failure instanceof Failure) {
            throw $this->failure;
        }

        return $this->core;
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
        $this->live();

        return $result;
    }

    private function flush(): void
    {
        $now = hrtime(true);

        try {
            while (($datagram = $this->core->transmit($now)) !== null) {
                $this->datagrams->send($datagram);
            }
        } catch (Failure $unreachable) {
            $this->unreachable($unreachable);
        }
    }

    private function unreachable(Failure $unreachable): void
    {
        if ($this->core->failure() instanceof Failure) {
            return;
        }

        if ($unreachable->failure === NetworkFailure::Connect && $this->core->answered()) {
            $this->core->unreachable();
        } else {
            $this->failure = $unreachable;
        }
    }
}
