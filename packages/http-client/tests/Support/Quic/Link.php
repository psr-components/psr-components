<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use Closure;
use PsrComponents\Http\Client\Internal\Quic\Php\Core;
use PsrComponents\Http\Client\Internal\Quic\Php\Packets;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketType;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

final class Link
{
    public const int MS = 1_000_000;

    public int $now = 0;

    /** @var array{up: list<string>, down: list<string>} */
    public array $sent = ['up' => [], 'down' => []];

    /** @var array{up: int, down: int} */
    public array $lost = ['up' => 0, 'down' => 0];

    /** @var list<array{int, int, string, string}> */
    private array $flying = [];

    private int $sequence = 0;

    private readonly Randomizer $random;

    /**
     * @param array{loss?: float, reorder?: float, duplicate?: float, corrupt?: float} $up
     * @param array{loss?: float, reorder?: float, duplicate?: float, corrupt?: float} $down
     */
    public function __construct(
        public readonly Core $client,
        public readonly TestServer $server,
        int $seed = 1,
        private readonly int $delay = 10 * self::MS,
        private readonly array $up = [],
        private readonly array $down = [],
    ) {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    public static function carriesInitial(string $datagram): bool
    {
        foreach (Packets::split($datagram, \strlen(TestServer::SCID)) as $packet) {
            if ((Packets::peek($packet, \strlen(TestServer::SCID))[0] ?? null) === PacketType::Initial) {
                return true;
            }
        }

        return false;
    }

    public function run(Closure $until, int $limit): bool
    {
        for ($steps = 0; $steps < 100_000; ++$steps) {
            $this->flush();

            if ($until() === true) {
                return true;
            }

            $next = $this->next();

            if ($next === null || $next > $limit) {
                return false;
            }

            $this->now = max($this->now, $next);
            $this->deliver();

            if (($timer = $this->client->timer()) !== null && $timer <= $this->now) {
                $this->client->expire($this->now);
            }

            if (($timer = $this->server->timer()) !== null && $timer <= $this->now) {
                $this->server->expire($this->now);
            }
        }

        throw new RuntimeException('The link stepped 100,000 times without reaching its limit; an endpoint keeps a timer in the past.');
    }

    private function flush(): void
    {
        while (($datagram = $this->client->transmit($this->now)) !== null) {
            $this->send('up', $datagram);
        }

        while (($datagram = $this->server->transmit($this->now)) !== null) {
            $this->send('down', $datagram);
        }
    }

    private function send(string $direction, string $datagram): void
    {
        $this->sent[$direction][] = $datagram;
        $impairments = $direction === 'up' ? $this->up : $this->down;

        if ($this->random->nextFloat() < ($impairments['loss'] ?? 0.0)) {
            ++$this->lost[$direction];

            return;
        }

        if ($this->random->nextFloat() < ($impairments['corrupt'] ?? 0.0)) {
            $at = $this->random->getInt(0, \strlen($datagram) - 1);
            $datagram[$at] = \chr(\ord($datagram[$at]) ^ $this->random->getInt(1, 255));
        }

        $copies = $this->random->nextFloat() < ($impairments['duplicate'] ?? 0.0) ? 2 : 1;

        for ($copy = 0; $copy < $copies; ++$copy) {
            $extra = $this->random->nextFloat() < ($impairments['reorder'] ?? 0.0) ? $this->random->getInt(1, 2 * $this->delay) : 0;
            $this->flying[] = [$this->now + $this->delay + $extra, $this->sequence++, $direction, $datagram];
        }
    }

    private function next(): ?int
    {
        $times = array_filter([$this->client->timer(), $this->server->timer(), ...array_column($this->flying, 0)], static fn(?int $time): bool => $time !== null);

        return $times === [] ? null : min($times);
    }

    private function deliver(): void
    {
        usort($this->flying, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        while ($this->flying !== [] && $this->flying[0][0] <= $this->now) {
            [, , $direction, $datagram] = array_shift($this->flying);

            if ($direction === 'up') {
                $this->server->receive($datagram, $this->now);
            } else {
                $this->client->receive($datagram, $this->now);
            }
        }
    }
}
