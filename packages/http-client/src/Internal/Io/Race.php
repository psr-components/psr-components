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
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tls;

/**
 * @internal
 */
final class Race
{
    public const float DELAY = 0.25;

    private ?QuicConnection $quic = null;

    private ?Task $quicAttempt = null;

    private ?Task $tcpAttempt = null;

    private bool $racing = false;

    private bool $cancelled = false;

    /** @var list<Connection> */
    private array $connections = [];

    /**
     * @psalm-param Fiber $caller
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $caller
     * @param Closure(): void $broken
     */
    private function __construct(private readonly Loop $loop, private readonly Fiber $caller, private readonly Closure $broken, private readonly Deadline $deadline) {}

    /** @param Closure(): void $broken */
    public static function connect(UriInterface $uri, Tls $tls, float $connectTimeout, Deadline $deadline, Http2 $http2, Closure $broken): Connection
    {
        $race = new self(Loop::running(), Fiber::getCurrent() ?? throw new LogicException('A race runs only inside Loop::run().'), $broken, $deadline);
        $kept = null;

        try {
            return $kept = $race->run($uri, $tls, $connectTimeout, $http2);
        } finally {
            $race->release($kept);
        }
    }

    private function run(UriInterface $uri, Tls $tls, float $connectTimeout, Http2 $http2): Connection
    {
        $deadline = $this->deadline;
        $quic = $this->attempt(fn(): Connection => Connector::quic($uri, $tls, $connectTimeout, $deadline, $this->dialed(...)), $this->quicDone(...));
        $this->quicAttempt = $quic;
        $this->await(Deadline::in(self::DELAY), $quic);

        if ($quic->done) {
            $outcome = self::outcome($quic);

            if ($outcome instanceof Connection) {
                return $outcome;
            }

            $this->blame();

            return Connector::open($uri, $tls, $connectTimeout, $deadline, $http2);
        }

        $this->racing = true;
        $tcp = $this->attempt(static fn(): Connection => Connector::open($uri, $tls, $connectTimeout, $deadline, $http2), $this->tcpDone(...));
        $this->tcpAttempt = $tcp;
        $this->await(null, $quic, $tcp);

        return $this->connections[0] ?? self::connection(self::outcome($tcp));
    }

    private function dialed(QuicConnection $quic): void
    {
        $this->quic = $quic;
    }

    private function quicDone(Connection|Failure $outcome): void
    {
        if ($outcome instanceof Connection) {
            $this->connections[] = $outcome;
        }

        if ($this->cancelled || !$this->racing || \count($this->connections) > 1) {
            return;
        }

        if ($outcome instanceof Connection) {
            $this->stop($this->tcpAttempt);
        } elseif ($this->connections === []) {
            $this->blame();
        }
    }

    private function tcpDone(Connection|Failure $outcome): void
    {
        if (!$outcome instanceof Connection) {
            return;
        }

        $this->connections[] = $outcome;

        if ($this->cancelled || \count($this->connections) > 1 || $this->quicAttempt?->done !== false) {
            return;
        }

        if ($this->quic?->answered() !== true) {
            $this->blame();
        }

        $this->quic?->close(ErrorCode::NoError->value);
        $this->stop($this->quicAttempt);
    }

    private function blame(): void
    {
        if ($this->quic?->answered() !== true || !$this->deadline->passed()) {
            ($this->broken)();
        }
    }

    private function release(?Connection $kept): void
    {
        $this->cancelled = true;

        if ($this->quicAttempt?->done === false) {
            $this->quic?->close(ErrorCode::NoError->value);
            $this->stop($this->quicAttempt);
        }

        $this->stop($this->tcpAttempt);

        foreach ($this->connections as $connection) {
            if ($connection !== $kept) {
                $connection->close();
            }
        }
    }

    private function stop(?Task $attempt): void
    {
        if (!$attempt instanceof Task || $attempt->done || !$attempt->fiber->isSuspended()) {
            return;
        }

        $this->loop->cancel($attempt->fiber);
        $attempt->fiber->throw(new Failure(NetworkFailure::Connect, 'the connection race for this origin ended before this attempt finished'));
    }

    /**
     * @param Closure(): Connection $connect
     * @param Closure(Connection|Failure): void $done
     */
    private function attempt(Closure $connect, Closure $done): Task
    {
        return $this->loop->spawn(function () use ($connect, $done): Connection|Failure {
            try {
                $outcome = $connect();
            } catch (Failure $failure) {
                $outcome = $failure;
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

    private static function outcome(Task $task): Connection|Failure
    {
        /** @var Connection|Failure $outcome */
        $outcome = $task->result;

        return $outcome;
    }

    private static function connection(Connection|Failure $outcome): Connection
    {
        return $outcome instanceof Connection ? $outcome : throw $outcome;
    }
}
