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
use SplMinHeap;

final class Link
{
    public const int MS = 1_000_000;

    public int $now = 0;

    /** @var array{up: list<string>, down: list<string>} */
    public array $sent = ['up' => [], 'down' => []];

    /** @var array{up: int, down: int} */
    public array $lost = ['up' => 0, 'down' => 0];

    /** @var SplMinHeap<array{int, int, string, string}> */
    private readonly SplMinHeap $flying;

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
        $this->flying = new SplMinHeap();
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

            $this->flush();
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
        [$loss, $corrupt, $position, $flip, $duplicate] = [$this->random->nextFloat(), $this->random->nextFloat(), $this->random->nextInt(), $this->random->nextInt(), $this->random->nextFloat()];
        $reorders = [[$this->random->nextFloat(), $this->random->nextInt()], [$this->random->nextFloat(), $this->random->nextInt()]];

        if ($loss < ($impairments['loss'] ?? 0.0)) {
            ++$this->lost[$direction];

            return;
        }

        if ($corrupt < ($impairments['corrupt'] ?? 0.0)) {
            $at = $position % \strlen($datagram);
            $datagram[$at] = \chr(\ord($datagram[$at]) ^ (1 + $flip % 255));
        }

        foreach (\array_slice($reorders, 0, $duplicate < ($impairments['duplicate'] ?? 0.0) ? 2 : 1) as [$reorder, $extra]) {
            $late = $reorder < ($impairments['reorder'] ?? 0.0) ? 1 + $extra % (2 * $this->delay) : 0;
            $this->flying->insert([$this->now + $this->delay + $late, $this->sequence++, $direction, $datagram]);
        }
    }

    private function next(): ?int
    {
        $times = array_filter([$this->client->timer(), $this->server->timer(), $this->flying->isEmpty() ? null : $this->flying->top()[0]], static fn(?int $time): bool => $time !== null);

        return $times === [] ? null : min($times);
    }

    private function deliver(): void
    {
        while (!$this->flying->isEmpty() && $this->flying->top()[0] <= $this->now) {
            [, , $direction, $datagram] = $this->flying->extract();

            if ($direction === 'up') {
                $this->server->receive($datagram, $this->now);
            } else {
                $this->client->receive($datagram, $this->now);
            }
        }
    }
}
