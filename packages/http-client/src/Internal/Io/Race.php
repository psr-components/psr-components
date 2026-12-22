<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Closure;
use Fiber;
use LogicException;
use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Tls;
use Throwable;

/**
 * @internal
 */
final class Race
{
    public const float DELAY = 0.25;

    private ?QuicConnection $quic = null;

    /** @var resource|closed-resource|null */
    private mixed $socket = null;

    private bool $racing = false;

    private bool $quicFinished = false;

    private ?Connection $winner = null;

    /**
     * @psalm-param Fiber $caller
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $caller
     * @param Closure(): void $broken
     */
    private function __construct(private readonly Loop $loop, private readonly Fiber $caller, private readonly Closure $broken) {}

    /** @param Closure(): void $broken */
    public static function connect(UriInterface $uri, Tls $tls, float $connectTimeout, Deadline $deadline, Http2 $http2, Closure $broken): Connection
    {
        $race = new self(Loop::running(), Fiber::getCurrent() ?? throw new LogicException('A race runs only inside Loop::run().'), $broken);
        $quic = $race->attempt(static fn(): Connection => Connector::quic($uri, $tls, $connectTimeout, $deadline, $race->dialedQuic(...)), $race->quicDone(...));
        $race->await(Deadline::in(self::DELAY), $quic);

        if ($quic->done) {
            $outcome = self::outcome($quic);

            if ($outcome instanceof Connection) {
                return $outcome;
            }

            $broken();

            return Connector::open($uri, $tls, $connectTimeout, $deadline, $http2);
        }

        $race->racing = true;
        $tcp = $race->attempt(static fn(): Connection => Connector::open($uri, $tls, $connectTimeout, $deadline, $http2, $race->dialedTcp(...)), $race->tcpDone(...));
        $race->await(null, $quic, $tcp);

        return $race->winner ?? self::connection(self::outcome($tcp));
    }

    private function dialedQuic(QuicConnection $quic): void
    {
        $this->quic = $quic;
    }

    /** @param resource $socket */
    private function dialedTcp(mixed $socket): void
    {
        $this->socket = $socket;
    }

    private function quicDone(Connection|Throwable $outcome): void
    {
        $this->quicFinished = true;

        if (!$this->racing) {
            return;
        }

        if ($outcome instanceof Connection) {
            $this->winner = $outcome;

            if (\is_resource($this->socket)) {
                fclose($this->socket);
            }

            return;
        }

        if (!$this->winner instanceof Connection) {
            ($this->broken)();
        }
    }

    private function tcpDone(Connection|Throwable $outcome): void
    {
        if (!$outcome instanceof Connection) {
            return;
        }

        $this->winner = $outcome;

        if (!$this->quicFinished) {
            if ($this->quic?->answered() !== true) {
                ($this->broken)();
            }

            $this->quic?->close(ErrorCode::NoError->value);
        }
    }

    /**
     * @param Closure(): Connection $connect
     * @param Closure(Connection|Throwable): void $done
     */
    private function attempt(Closure $connect, Closure $done): Task
    {
        return $this->loop->spawn(function () use ($connect, $done): Connection|Throwable {
            try {
                $outcome = $connect();
            } catch (Throwable $error) {
                $outcome = $error;
            }

            $done($outcome);
            $this->loop->wake($this->caller);

            return $outcome;
        });
    }

    private function await(?Deadline $deadline, Task ...$tasks): void
    {
        foreach ($tasks as $task) {
            while (!$task->done) {
                if (!$this->loop->park($deadline)) {
                    return;
                }
            }
        }
    }

    private static function outcome(Task $task): Connection|Throwable
    {
        /** @var Connection|Throwable $outcome */
        $outcome = $task->result;

        return $outcome;
    }

    private static function connection(Connection|Throwable $outcome): Connection
    {
        return $outcome instanceof Connection ? $outcome : throw $outcome;
    }
}
