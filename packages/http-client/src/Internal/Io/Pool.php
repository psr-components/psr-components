<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Fiber;
use LogicException;
use PsrComponents\Http\Client\NetworkFailure;
use Throwable;

final class Pool
{
    private const int TOTAL = 64;

    /** @var list<Connection> */
    private array $idle = [];

    /** @var array<string, int> */
    private array $open = [];

    /**
     * @var array<string, array<int, array{Fiber, Loop}>>
     * @psalm-var array<string, array<int, array{Fiber, Loop}>>
     * @phpstan-var array<string, array<int, array{Fiber<mixed, mixed, mixed, mixed>, Loop}>>
     */
    private array $waiting = [];

    /** @var array<int, Connection|true> */
    private array $handed = [];

    public function __construct(private readonly float $idleSeconds = 30, private readonly int $perOrigin = 8) {}

    public function acquire(string $origin, Deadline $deadline): ?Connection
    {
        $idle = $this->take($origin);

        if ($idle instanceof Connection) {
            return $idle;
        }

        if (($this->open[$origin] ?? 0) < $this->perOrigin) {
            $this->open[$origin] = ($this->open[$origin] ?? 0) + 1;

            return null;
        }

        return $this->wait($origin, $deadline);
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

        if (count($this->idle) >= self::TOTAL) {
            $this->evict(0);
        }

        $this->idle[] = $connection;
    }

    public function discard(Connection $connection): void
    {
        $connection->close();
        $this->vacate($connection->origin);
    }

    public function vacate(string $origin): void
    {
        if ($this->hand($origin, true)) {
            return;
        }

        $open = ($this->open[$origin] ?? 0) - 1;

        if ($open > 0) {
            $this->open[$origin] = $open;
        } else {
            unset($this->open[$origin]);
        }
    }

    private function wait(string $origin, Deadline $deadline): ?Connection
    {
        $loop = Loop::running();
        $fiber = Fiber::getCurrent() ?? throw new LogicException('A loop wait runs only inside Loop::run().');
        $id = spl_object_id($fiber);
        $this->waiting[$origin][$id] = [$fiber, $loop];

        try {
            $loop->park($deadline);
        } catch (Throwable $error) {
            $this->giveBack($origin, $this->claim($origin, $id));

            throw $error;
        }

        $given = $this->claim($origin, $id);

        if ($given !== null && !$deadline->passed()) {
            return $given === true ? null : $given;
        }

        $this->giveBack($origin, $given);

        throw new Failure(NetworkFailure::Timeout, sprintf('no connection to %s became free before the timeout passed', $origin));
    }

    private function claim(string $origin, int $id): Connection|true|null
    {
        unset($this->waiting[$origin][$id]);

        if (($this->waiting[$origin] ?? null) === []) {
            unset($this->waiting[$origin]);
        }

        $given = $this->handed[$id] ?? null;
        unset($this->handed[$id]);

        return $given;
    }

    private function giveBack(string $origin, Connection|true|null $given): void
    {
        if ($given instanceof Connection) {
            $this->release($given);
        } elseif ($given === true) {
            $this->vacate($origin);
        }
    }

    private function hand(string $origin, Connection|true $what): bool
    {
        foreach ($this->waiting[$origin] ?? [] as $id => [$fiber, $loop]) {
            unset($this->waiting[$origin][$id]);
            $this->handed[$id] = $what;
            $loop->wake($fiber);

            return true;
        }

        return false;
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
    }

    private function evict(int $index): void
    {
        $connection = $this->idle[$index];
        array_splice($this->idle, $index, 1);
        $this->discard($connection);
    }
}
