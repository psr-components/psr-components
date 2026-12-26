<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Fiber;
use LogicException;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Runtime;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Http3;
use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
use PsrComponents\Http\Client\Internal\Http2\Session;
use PsrComponents\Http\Client\Internal\Http3\Qpack\Encoder;
use PsrComponents\Http\Client\Internal\Http3\Session as Http3Session;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\NetworkFailure;
use Throwable;

/**
 * @internal
 */
final class Pool
{
    private const int TOTAL = 64;

    private const float POLL = 0.05;

    /** @var list<Connection> */
    private array $idle = [];

    /** @var array<string, array<int, Connection>> */
    private array $shared = [];

    /** @var array<int, int> */
    private array $streams = [];

    /** @var array<string, int> */
    private array $open = [];

    /** @var array<string, bool> */
    private array $sharing = [];

    /** @var array<string, true> */
    private array $pending = [];

    /**
     * @var array<string, array<int, array{Fiber, Loop, bool, ?Connection}|array{Condition, bool, ?Connection}>>
     * @psalm-var array<string, array<int, array{Fiber, Loop, bool, ?Connection}|array{Condition, bool, ?Connection}>>
     * @phpstan-var array<string, array<int, array{Fiber<mixed, mixed, mixed, mixed>, Loop, bool, ?Connection}|array{Condition, bool, ?Connection}>>
     */
    private array $waiting = [];

    /** @var array<int, Connection|Failure|true> */
    private array $handed = [];

    /** @param list<string> $credentials */
    public function __construct(private readonly float $idleSeconds = 30, private readonly int $perOrigin = 8, private readonly Http2 $http2 = Http2::Off, private readonly array $credentials = [], private readonly Http3 $http3 = Http3::Off) {}

    public function acquire(string $origin, Deadline $deadline, bool $fresh = false, ?Connection $avoid = null): ?Connection
    {
        if (!$fresh) {
            $available = $this->stream($origin, $avoid) ?? $this->take($origin);

            if ($available instanceof Connection) {
                return $available;
            }
        } elseif (($this->open[$origin] ?? 0) >= $this->perOrigin) {
            $this->spare($origin);
        }

        if (($fresh || !isset($this->pending[$origin])) && ($this->open[$origin] ?? 0) < $this->perOrigin) {
            $this->open[$origin] = ($this->open[$origin] ?? 0) + 1;

            if (!$fresh && ($this->sharing[$origin] ?? true) && $this->mayShare($origin)) {
                $this->pending[$origin] = true;
            }

            return null;
        }

        return $this->wait($origin, $deadline, $fresh, $avoid);
    }

    public function opened(Connection $connection): void
    {
        $session = $connection->shared() ? $this->sessionFor($connection) : null;
        $origin = $connection->origin;
        unset($this->pending[$origin]);
        $this->sharing[$origin] = $connection->shared();

        if (!$session instanceof Multiplexed) {
            while (($this->open[$origin] ?? 0) < $this->perOrigin && $this->hand($origin, true)) {
                $this->open[$origin] = ($this->open[$origin] ?? 0) + 1;
            }

            return;
        }

        $this->shared[$origin][spl_object_id($connection)] = $connection;
        $this->streams[spl_object_id($connection)] = 1;
        $session->alive();
        $this->share($connection);
    }

    public function failed(string $origin, ?Failure $failure = null): void
    {
        if (isset($this->pending[$origin]) && $failure instanceof Failure) {
            foreach ($this->waiting[$origin] ?? [] as $id => $waiter) {
                $this->handed[$id] = $failure;
                self::wake($waiter);
            }

            unset($this->waiting[$origin]);
        }

        unset($this->pending[$origin]);
        $this->vacate($origin);
    }

    public function finished(Connection $connection): void
    {
        $id = spl_object_id($connection);
        $this->streams[$id] = max(0, ($this->streams[$id] ?? 1) - 1);
        $usable = $this->session($connection) instanceof Multiplexed;

        if ($usable && $this->streams[$id] === 0) {
            $connection->idle();
        }

        $this->share($connection);

        if ($this->streams[$id] > 0 || ($usable && !array_any($this->waiting[$connection->origin] ?? [], self::fresh(...)))) {
            $this->trim();

            return;
        }

        $this->discard($connection);
    }

    public function take(string $origin): ?Connection
    {
        $this->sweep();

        for ($i = count($this->idle) - 1; $i >= 0; --$i) {
            $connection = $this->idle[$i];

            if ($connection->origin !== $origin) {
                continue;
            }

            array_splice($this->idle, $i, 1);

            if ($connection->alive()) {
                return $connection;
            }

            $this->discard($connection);
        }

        return null;
    }

    public function release(Connection $connection): void
    {
        if (!$connection->reusable) {
            $this->discard($connection);

            return;
        }

        $connection->idle();

        if ($this->hand($connection->origin, $connection)) {
            return;
        }

        $this->sweep();
        $sameOrigin = array_keys(array_filter($this->idle, static fn(Connection $idle): bool => $idle->origin === $connection->origin));

        if (count($sameOrigin) >= $this->perOrigin) {
            $this->evict($sameOrigin[0]);
        }

        $this->idle[] = $connection;
        $this->trim();
    }

    public function discard(Connection $connection): void
    {
        $id = spl_object_id($connection);
        $held = !$connection->shared() || isset($this->shared[$connection->origin][$id]);
        unset($this->shared[$connection->origin][$id], $this->streams[$id]);

        if (($this->shared[$connection->origin] ?? null) === []) {
            unset($this->shared[$connection->origin]);
        }

        $connection->close();

        if ($held) {
            $this->vacate($connection->origin);
        }
    }

    public function vacate(string $origin): void
    {
        if (!isset($this->pending[$origin]) && $this->hand($origin, true)) {
            return;
        }

        $open = ($this->open[$origin] ?? 0) - 1;

        if ($open > 0) {
            $this->open[$origin] = $open;
        } else {
            unset($this->open[$origin]);
        }
    }

    private function spare(string $origin): void
    {
        foreach ($this->shared[$origin] ?? [] as $id => $connection) {
            if ($this->streams[$id] === 0) {
                $this->discard($connection);

                return;
            }
        }

        foreach ($this->idle as $index => $connection) {
            if ($connection->origin === $origin) {
                $this->evict($index);

                return;
            }
        }
    }

    private function sessionFor(Connection $connection): Multiplexed
    {
        try {
            return $connection->session ??= $connection->quic instanceof QuicConnection
                ? new Http3Session($connection->quic, new Encoder($this->credentials), onLimit: fn() => $this->share($connection), kick: $connection->closing)
                : new Session($connection, new Hpack(credentials: $this->credentials), onLimit: fn() => $this->share($connection));
        } catch (Throwable $error) {
            $connection->close();

            throw $error;
        }
    }

    private function mayShare(string $origin): bool
    {
        return $this->http2 === Http2::PriorKnowledge || (($this->http2 === Http2::Negotiate || $this->http3 !== Http3::Off) && str_starts_with($origin, 'https://'));
    }

    private function session(Connection $connection): ?Multiplexed
    {
        $session = $connection->session;

        return $connection->reusable && $session instanceof Multiplexed && !$session->closed() && !$session->draining() ? $session : null;
    }

    private function stream(string $origin, ?Connection $avoid): ?Connection
    {
        $this->sweep();

        foreach ($this->shared[$origin] ?? [] as $id => $connection) {
            if ($connection === $avoid) {
                continue;
            }

            if ($this->unused($connection) && !$connection->alive()) {
                if ($this->unused($connection)) {
                    $this->discard($connection);
                }

                continue;
            }

            $session = $this->session($connection);

            if (!$session instanceof Multiplexed || $this->streams[$id] >= $session->limit()) {
                continue;
            }

            ++$this->streams[$id];

            return $connection;
        }

        return null;
    }

    private function share(Connection $connection): void
    {
        $id = spl_object_id($connection);

        foreach ($this->waiting[$connection->origin] ?? [] as $key => $waiter) {
            $session = $this->session($connection);

            if (!$session instanceof Multiplexed || $this->streams[$id] >= $session->limit()) {
                return;
            }

            if (self::fresh($waiter) || self::avoid($waiter) === $connection) {
                continue;
            }

            unset($this->waiting[$connection->origin][$key]);
            ++$this->streams[$id];
            $this->handed[$key] = $connection;
            self::wake($waiter);
        }
    }

    private function trim(): void
    {
        $open = count($this->idle);

        foreach ($this->shared as $connections) {
            $open += count($connections);
        }

        if ($open <= self::TOTAL) {
            return;
        }

        $idle = [...$this->idle, ...array_filter(array_merge(...array_values($this->shared)), fn(Connection $connection): bool => $this->streams[spl_object_id($connection)] === 0)];
        $since = array_map(static fn(Connection $connection): int => $connection->idleSince, $idle);
        asort($since);

        foreach (array_slice(array_keys($since), 0, max(0, count($since) - self::TOTAL)) as $key) {
            $index = array_search($idle[$key], $this->idle, true);
            $index === false ? $this->discard($idle[$key]) : $this->evict($index);
        }
    }

    /** @phpstan-impure */
    private function unused(Connection $connection): bool
    {
        return ($this->streams[spl_object_id($connection)] ?? null) === 0;
    }

    /** @return list<Connection> */
    private function stalled(string $origin): array
    {
        return array_values(array_filter($this->shared[$origin] ?? [], fn(Connection $connection): bool => $this->streams[spl_object_id($connection)] === 0 && $this->session($connection)?->limit() === 0));
    }

    private function wait(string $origin, Deadline $deadline, bool $fresh, ?Connection $avoid): ?Connection
    {
        if (Runtime::running()) {
            $waiter = [new Condition(), $fresh, $avoid];
        } else {
            $loop = Loop::running();
            $waiter = [Fiber::getCurrent() ?? throw new LogicException('A loop wait runs only inside Loop::run().'), $loop, $fresh, $avoid];
        }

        $id = spl_object_id($waiter[0]);
        $this->waiting[$origin][$id] = $waiter;

        try {
            do {
                $stalled = $this->stalled($origin);
                self::park($waiter, $deadline, $stalled !== []);

                foreach ($stalled as $connection) {
                    if ($this->unused($connection) && !$connection->alive() && $this->unused($connection)) {
                        $this->discard($connection);
                    }
                }
            } while (!isset($this->handed[$id]) && !$deadline->passed());
        } catch (Throwable $error) {
            $this->giveBack($origin, $this->claim($origin, $id));

            throw $error;
        }

        $given = $this->claim($origin, $id);

        if ($given instanceof Failure) {
            throw $given;
        }

        if ($given !== null && !$deadline->passed()) {
            return $given === true ? null : $given;
        }

        $this->giveBack($origin, $given);

        throw new Failure(NetworkFailure::Timeout, sprintf('no connection to %s became free before the timeout passed', $origin));
    }

    private function claim(string $origin, int $id): Connection|Failure|true|null
    {
        unset($this->waiting[$origin][$id]);

        if (($this->waiting[$origin] ?? null) === []) {
            unset($this->waiting[$origin]);
        }

        $given = $this->handed[$id] ?? null;
        unset($this->handed[$id]);

        return $given;
    }

    private function giveBack(string $origin, Connection|Failure|true|null $given): void
    {
        if ($given instanceof Connection) {
            $given->shared() ? $this->finished($given) : $this->release($given);
        } elseif ($given === true) {
            $this->vacate($origin);
        }
    }

    private function hand(string $origin, Connection|Failure|true $what): bool
    {
        foreach ($this->waiting[$origin] ?? [] as $id => $waiter) {
            unset($this->waiting[$origin][$id]);

            if (self::fresh($waiter) && $what instanceof Connection) {
                $what->close();
                $what = true;
            }

            $this->handed[$id] = $what;
            self::wake($waiter);

            return true;
        }

        return false;
    }

    /**
     * @param array{Fiber, Loop, bool, ?Connection}|array{Condition, bool, ?Connection} $waiter
     * @psalm-param array{Fiber, Loop, bool, ?Connection}|array{Condition, bool, ?Connection} $waiter
     * @phpstan-param array{Fiber<mixed, mixed, mixed, mixed>, Loop, bool, ?Connection}|array{Condition, bool, ?Connection} $waiter
     */
    private static function park(array $waiter, Deadline $deadline, bool $stalled): void
    {
        if ($waiter[0] instanceof Condition) {
            $waiter[0]->wait($stalled ? min($deadline->remaining(), self::POLL) : $deadline->remaining());
        } else {
            $waiter[1]->park($stalled ? $deadline->earlier(Deadline::in(self::POLL)) : $deadline);
        }
    }

    /**
     * @param array{Fiber, Loop, bool, ?Connection}|array{Condition, bool, ?Connection} $waiter
     * @psalm-param array{Fiber, Loop, bool, ?Connection}|array{Condition, bool, ?Connection} $waiter
     * @phpstan-param array{Fiber<mixed, mixed, mixed, mixed>, Loop, bool, ?Connection}|array{Condition, bool, ?Connection} $waiter
     */
    private static function fresh(array $waiter): bool
    {
        return $waiter[0] instanceof Condition ? $waiter[1] : $waiter[2];
    }

    /**
     * @param array{Fiber, Loop, bool, ?Connection}|array{Condition, bool, ?Connection} $waiter
     * @psalm-param array{Fiber, Loop, bool, ?Connection}|array{Condition, bool, ?Connection} $waiter
     * @phpstan-param array{Fiber<mixed, mixed, mixed, mixed>, Loop, bool, ?Connection}|array{Condition, bool, ?Connection} $waiter
     */
    private static function avoid(array $waiter): ?Connection
    {
        return $waiter[0] instanceof Condition ? $waiter[2] : $waiter[3];
    }

    /**
     * @param array{Fiber, Loop, bool, ?Connection}|array{Condition, bool, ?Connection} $waiter
     * @psalm-param array{Fiber, Loop, bool, ?Connection}|array{Condition, bool, ?Connection} $waiter
     * @phpstan-param array{Fiber<mixed, mixed, mixed, mixed>, Loop, bool, ?Connection}|array{Condition, bool, ?Connection} $waiter
     */
    private static function wake(array $waiter): void
    {
        if ($waiter[0] instanceof Condition) {
            $waiter[0]->wake();
        } else {
            $waiter[1]->wake($waiter[0]);
        }
    }

    private function sweep(): void
    {
        $kept = [];

        foreach ($this->idle as $connection) {
            if ($connection->idleFor() > $this->idleSeconds) {
                $this->discard($connection);
            } else {
                $kept[] = $connection;
            }
        }

        $this->idle = $kept;

        foreach ($this->shared as $connections) {
            foreach ($connections as $id => $connection) {
                if ($this->streams[$id] === 0 && $connection->idleFor() > $this->idleSeconds) {
                    $this->discard($connection);
                }
            }
        }
    }

    private function evict(int $index): void
    {
        $connection = $this->idle[$index];
        array_splice($this->idle, $index, 1);
        $this->discard($connection);
    }
}
