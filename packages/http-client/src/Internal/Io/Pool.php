<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

final class Pool
{
    private const int PER_ORIGIN = 8;

    private const int TOTAL = 64;

    /** @var list<Connection> */
    private array $idle = [];

    public function __construct(private readonly float $idleSeconds = 30) {}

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

            $connection->close();
        }

        return null;
    }

    public function release(Connection $connection): void
    {
        if (!$connection->reusable) {
            $connection->close();

            return;
        }

        $this->sweep();
        $connection->idle();
        $sameOrigin = array_keys(array_filter($this->idle, static fn(Connection $idle): bool => $idle->origin === $connection->origin));

        if (count($sameOrigin) >= self::PER_ORIGIN) {
            $this->evict($sameOrigin[0]);
        }

        if (count($this->idle) >= self::TOTAL) {
            $this->evict(0);
        }

        $this->idle[] = $connection;
    }

    private function sweep(): void
    {
        $kept = [];

        foreach ($this->idle as $connection) {
            if ($connection->idleFor() > $this->idleSeconds) {
                $connection->close();
            } else {
                $kept[] = $connection;
            }
        }

        $this->idle = $kept;
    }

    private function evict(int $index): void
    {
        $this->idle[$index]->close();
        array_splice($this->idle, $index, 1);
    }
}
