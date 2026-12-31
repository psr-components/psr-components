<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Ext;

use Closure;
use Override;
use PsrComponents\Async\Condition;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Ready;
use PsrComponents\Http\Client\Internal\Quic\Failures;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Internal\Tls13\Alert;
use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Ext\Quic\Connection;
use PsrComponents\Http\Ext\Quic\Exception;
use Throwable;

/**
 * @internal
 */
final class ExtQuicConnection implements QuicConnection
{
    private ?Failure $failure = null;

    private bool $verified = false;

    /** @param (Closure(int): string)|null $applicationError */
    private function __construct(
        private readonly Connection $connection,
        private readonly string $address,
        private readonly string $host,
        private readonly int $port,
        private readonly Tls $tls,
        private readonly ?Closure $applicationError,
    ) {}

    /**
     * @param list<string> $alpn
     * @param (Closure(int): string)|null $applicationError
     */
    public static function connect(string $address, string $host, int $port, Tls $tls, array $alpn, ?Closure $applicationError = null): self
    {
        $undialable = Failures::undialable($address, $port);

        if ($undialable instanceof Failure) {
            throw $undialable;
        }

        $local = TransportParameters::client('');

        try {
            $connection = Connection::connect($address, $port, trim($host, '[]'), $alpn, [
                'maxIdleTimeout' => $local->maxIdleTimeout,
                'initialMaxData' => $local->initialMaxData,
                'initialMaxStreamDataBidiLocal' => $local->initialMaxStreamDataBidiLocal,
                'initialMaxStreamDataBidiRemote' => $local->initialMaxStreamDataBidiRemote,
                'initialMaxStreamDataUni' => $local->initialMaxStreamDataUni,
                'initialMaxStreamsBidi' => $local->initialMaxStreamsBidi,
                'initialMaxStreamsUni' => $local->initialMaxStreamsUni,
                'ackDelayExponent' => $local->ackDelayExponent,
                'maxAckDelay' => $local->maxAckDelay,
                'activeConnectionIdLimit' => $local->activeConnectionIdLimit,
            ]);
        } catch (Exception $error) {
            throw self::translate($error, $address, $port, null, $applicationError);
        }

        return new self($connection, $address, $host, $port, $tls, $applicationError);
    }

    #[Override]
    public function wait(float $seconds, ?Condition $kick = null): void
    {
        /** @var resource $socket */
        $socket = $this->guard(fn(): mixed => $this->connection->socket());

        Ready::readable($socket, $seconds, $kick);
    }

    #[Override]
    public function nextTimer(): ?float
    {
        return $this->guard(fn(): ?float => $this->connection->nextTimer());
    }

    #[Override]
    public function process(): void
    {
        if ($this->failure instanceof Failure) {
            throw $this->failure;
        }

        $this->guard(fn() => $this->connection->process());

        if (!$this->verified) {
            $this->verify();
        }
    }

    #[Override]
    public function established(): bool
    {
        return $this->guard(fn(): bool => $this->connection->established());
    }

    #[Override]
    public function answered(): bool
    {
        return $this->guard(fn(): bool => $this->connection->answered());
    }

    #[Override]
    public function alpn(): string
    {
        return $this->guard(fn(): string => $this->connection->alpn());
    }

    #[Override]
    public function openBidirectional(): ?int
    {
        return $this->guard(fn(): ?int => $this->connection->openBidirectional());
    }

    #[Override]
    public function availableBidirectional(): int
    {
        return $this->guard(fn(): int => $this->connection->availableBidirectional());
    }

    #[Override]
    public function openUnidirectional(): ?int
    {
        return $this->guard(fn(): ?int => $this->connection->openUnidirectional());
    }

    #[Override]
    public function write(int $stream, string $bytes, bool $fin = false): int
    {
        return $this->guard(fn(): int => $this->connection->write($stream, $bytes, $fin));
    }

    #[Override]
    public function writable(int $stream): int
    {
        return $this->guard(fn(): int => $this->connection->writable($stream));
    }

    #[Override]
    public function read(int $stream): string
    {
        return $this->guard(fn(): string => $this->connection->read($stream));
    }

    #[Override]
    public function finished(int $stream): bool
    {
        return $this->guard(fn(): bool => $this->connection->finished($stream));
    }

    /** @return list<int> */
    #[Override]
    public function incoming(): array
    {
        return $this->guard(fn(): array => $this->connection->incoming());
    }

    #[Override]
    public function resetReceived(int $stream): ?int
    {
        return $this->guard(fn(): ?int => $this->connection->resetReceived($stream));
    }

    #[Override]
    public function resetFinalSize(int $stream): ?int
    {
        return $this->guard(fn(): ?int => $this->connection->resetFinalSize($stream));
    }

    #[Override]
    public function stopReceived(int $stream): ?int
    {
        return $this->guard(fn(): ?int => $this->connection->stopReceived($stream));
    }

    #[Override]
    public function reset(int $stream, int $code): void
    {
        $this->guard(fn() => $this->connection->reset($stream, $code));
    }

    #[Override]
    public function stop(int $stream, int $code): void
    {
        $this->guard(fn() => $this->connection->stop($stream, $code));
    }

    #[Override]
    public function keepAlive(bool $on): void
    {
        $this->guard(fn() => $this->connection->keepAlive($on));
    }

    #[Override]
    public function close(int $code, string $reason = ''): void
    {
        $this->guard(fn() => $this->connection->close($code, $reason));
    }

    #[Override]
    public function closed(): bool
    {
        return $this->guard(fn(): bool => $this->connection->closed());
    }

    private function verify(): void
    {
        $chain = $this->guard(fn(): ?array => $this->connection->pendingCertificates());

        if ($chain === null) {
            return;
        }

        $this->verified = true;

        try {
            new CertificateValidator($this->tls)->validate($chain, trim($this->host, '[]'));
        } catch (HandshakeFailure $failure) {
            $this->reject($failure->alert->value, $failure->getMessage());
        } catch (Throwable) {
            $this->reject(Alert::InternalError->value, 'the server certificate could not be checked because of an unexpected error. Report this to the psr-components maintainers');
        }

        $this->guard(fn() => $this->connection->verdict(null));
    }

    private function reject(int $alert, string $message): never
    {
        $this->failure ??= Failures::handshake($alert, $message);

        try {
            $this->connection->verdict($alert, $message);
        } catch (Exception) {
        }

        throw $this->failure;
    }

    /**
     * @template T
     *
     * @param Closure(): T $call
     *
     * @return T
     */
    private function guard(Closure $call): mixed
    {
        try {
            return $call();
        } catch (Exception $error) {
            throw $this->failure ??= self::translate($error, $this->address, $this->port, $this->connection, $this->applicationError);
        }
    }

    /** @param (Closure(int): string)|null $applicationError */
    private static function translate(Exception $e, string $address, int $port, ?Connection $connection, ?Closure $applicationError): Failure
    {
        return match ($e->event) {
            Exception::RESOLVE, Exception::CONNECT => Failures::dial($address, $port, $e->reason),
            Exception::REFUSED => $connection?->answered() === true ? Failures::unreachable(false) : Failures::refused($port, $address),
            Exception::UNREACHABLE => Failures::unreachable(),
            Exception::VERSION_NEGOTIATION => Failures::versionNegotiation(),
            Exception::HANDSHAKE => Failures::handshake((int) $e->alert, $e->reason),
            Exception::PROTOCOL => Failures::local((int) $e->error, $e->reason),
            Exception::PEER_CLOSED => Failures::peerClosed($e->application, (int) $e->error, $e->reason, $applicationError),
            Exception::CLOSED => $e->error === null ? Failures::socketClosed() : Failures::closed($e->error, $e->reason, $applicationError),
            Exception::IDLE => Failures::idle((int) $e->nanoseconds, $connection?->answered() ?? false),
            default => Failures::statelessReset(),
        };
    }
}
