<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Closure;
use Psr\Http\Message\UriInterface;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Dns\ResolverInterface;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Tls;

/**
 * @internal
 */
final class Race
{
    public const float DELAY = 0.25;

    private ?QuicConnection $quic = null;

    /** @var Task<Connection|Failure>|null */
    private ?Task $quicAttempt = null;

    /** @var Task<Connection|Failure>|null */
    private ?Task $tcpAttempt = null;

    private bool $racing = false;

    private bool $cancelled = false;

    /** @var list<Connection> */
    private array $connections = [];

    private readonly Condition $settled;

    /** @param Closure(): void $broken */
    private function __construct(private readonly Closure $broken, private readonly Deadline $deadline)
    {
        $this->settled = new Condition();
    }

    /** @param Closure(): void $broken */
    public static function connect(UriInterface $uri, Tls $tls, ResolverInterface $resolver, float $connectTimeout, Deadline $deadline, Http2 $http2, Closure $broken): Connection
    {
        $dial = Dial::to($uri, $connectTimeout, $deadline);
        $client = $dial->client($tls, Connector::alpn($http2));
        $addresses = $dial->addresses($resolver);
        $race = new self($broken, $deadline);
        $kept = null;

        try {
            return $kept = Scope::open(static fn(Scope $scope): Connection => $race->within($scope, $uri, $dial, $addresses, $client, $tls, $connectTimeout, $http2));
        } finally {
            $race->release($kept);
        }
    }

    /** @param non-empty-list<string> $addresses */
    private function within(Scope $scope, UriInterface $uri, Dial $dial, array $addresses, ?TlsClient $client, Tls $tls, float $connectTimeout, Http2 $http2): Connection
    {
        $overTcp = static fn(): Connection => Connector::opened($uri, $dial->connect($addresses, $client), $http2);

        try {
            $quic = $this->spawn($scope, fn(): Connection => Connector::handshake($uri, $dial, $addresses[0], $tls, $connectTimeout, $this->dialed(...)), $this->quicDone(...));
            $this->quicAttempt = $quic;
            $this->settled->wait(min(self::DELAY, $this->deadline->remaining()));

            if ($quic->done) {
                $outcome = $quic->await();

                if ($outcome instanceof Connection) {
                    return $outcome;
                }

                $this->blame();

                return $overTcp();
            }

            $this->racing = true;
            $tcp = $this->spawn($scope, $overTcp, $this->tcpDone(...));
            $this->tcpAttempt = $tcp;

            while ($this->connections === [] && !array_all([$quic, $tcp], static fn(Task $attempt): bool => $attempt->done)) {
                $this->settled->wait();
            }

            return $this->connections[0] ?? self::connection($tcp->await());
        } finally {
            $this->cancelled = true;
            $scope->cancel();
        }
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
            $this->tcpAttempt?->cancel();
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

        $this->quicAttempt->cancel();
    }

    private function blame(): void
    {
        if ($this->quic?->answered() !== true || !$this->deadline->passed()) {
            ($this->broken)();
        }
    }

    private function release(?Connection $kept): void
    {
        foreach ($this->connections as $connection) {
            if ($connection !== $kept) {
                $connection->close();
            }
        }
    }

    /**
     * @param Closure(): Connection $connect
     * @param Closure(Connection|Failure): void $done
     * @return Task<Connection|Failure>
     */
    private function spawn(Scope $scope, Closure $connect, Closure $done): Task
    {
        return $scope->spawn(function () use ($connect, $done): Connection|Failure {
            try {
                try {
                    $outcome = $connect();
                } catch (Failure $failure) {
                    $outcome = $failure;
                }

                $done($outcome);

                return $outcome;
            } finally {
                $this->settled->wake();
            }
        });
    }

    private static function connection(Connection|Failure $outcome): Connection
    {
        return $outcome instanceof Connection ? $outcome : throw $outcome;
    }
}
