<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use Closure;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\Php\Core;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class Pump
{
    public string $received = '';

    private int $written = 0;

    private bool $finWritten = false;

    public function __construct(private readonly Core $client, public readonly int $id, public readonly string $payload, private readonly int $chunk = 65_536) {}

    public static function bytes(int $seed, int $length): string
    {
        return new Randomizer(new Mt19937($seed))->getBytes($length);
    }

    public static function echo(QuicConnection $connection, string $payload): string
    {
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $id = (int) $connection->openBidirectional();
        $connection->write($id, $payload, true);
        $received = '';
        Driver::until($connection, static function () use ($connection, $id, &$received): bool {
            $received .= $connection->read($id);

            return $connection->finished($id);
        }, Deadline::in(10));

        return $received;
    }

    /**
     * @param list<self> $pumps
     *
     * @return Closure(): bool
     */
    public static function all(array $pumps): Closure
    {
        return static fn(): bool => !\in_array(false, array_map(static fn(self $pump): bool => $pump->step(), $pumps), true);
    }

    public function step(): bool
    {
        if (!$this->finWritten) {
            $piece = substr($this->payload, $this->written, $this->chunk);
            $last = $this->written + \strlen($piece) === \strlen($this->payload);
            $accepted = $this->client->write($this->id, $piece, $last);
            $this->written += $accepted;
            $this->finWritten = $last && $accepted === \strlen($piece);
        }

        $this->received .= $this->client->read($this->id);

        return $this->finWritten && $this->client->finished($this->id);
    }
}
