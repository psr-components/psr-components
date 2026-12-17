<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

final class Pool
{
    private const int PER_ORIGIN = 8;

    /** @var array<string, list<Connection>> */
    private array $idle = [];

    public function __construct(private readonly float $idleSeconds = 30) {}

    public function take(string $origin): ?Connection
    {
        $idle = $this->idle[$origin] ?? [];

        while (($connection = array_pop($idle)) !== null) {
            $this->idle[$origin] = $idle;

            if ($connection->idleFor() <= $this->idleSeconds && $connection->alive()) {
                return $connection;
            }

            $connection->close();
        }

        $this->idle[$origin] = [];

        return null;
    }

    public function release(Connection $connection): void
    {
        if (!$connection->reusable) {
            $connection->close();

            return;
        }

        $connection->idle();
        $idle = $this->idle[$connection->origin] ?? [];

        if (count($idle) >= self::PER_ORIGIN) {
            array_shift($idle)->close();
        }

        $idle[] = $connection;
        $this->idle[$connection->origin] = $idle;
    }
}
