<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Psr\Clock\ClockInterface;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Dns\Exceptions\ResolverClosed;

/** @internal */
final class Streams
{
    private const float IDLE = 10.0;

    private bool $closed = false;

    private int $process;

    /** @var array<string, Connection> */
    private array $connections = [];

    /** @var array<string, Condition> */
    private array $connecting = [];

    /** @var array<int, string> */
    private array $buffers = [];

    /** @var array<int, float> */
    private array $used = [];

    /** @var array<int, true> */
    private array $answered = [];

    /** @var array<int, true> */
    private array $reading = [];

    /** @var array<int, array<int, Condition>> */
    private array $waiting = [];

    /** @var array<int, array<int, string>> */
    private array $replies = [];

    /** @var array<int, bool> */
    private array $ended = [];

    public function __construct(private readonly ClockInterface $clock)
    {
        $this->process = Process::id();
    }

    public function exchange(string $address, int $port, int $id, string $query, int $until): ?string
    {
        $server = $address . '#' . $port;

        try {
            for ($again = true; ; $again = false) {
                $connection = $this->connection($server, $address, $port, $until);

                if (!$connection instanceof Connection) {
                    return null;
                }

                $reply = $this->converse($server, $connection, $id, $query, $until, $again);

                if ($reply !== false) {
                    return $reply;
                }
            }
        } catch (TimedOut) {
            return null;
        }
    }

    public function partial(): int
    {
        return array_sum(array_map(strlen(...), $this->buffers));
    }

    public function close(): void
    {
        $this->closed = true;

        foreach ($this->connections as $server => $connection) {
            $this->forget($server, $connection);
        }

        foreach ($this->connecting as $connecting) {
            $connecting->wakeAll();
        }

        foreach ($this->waiting as $waiters) {
            foreach ($waiters as $waiter) {
                $waiter->wake();
            }
        }
    }

    private function connection(string $server, string $address, int $port, int $until): ?Connection
    {
        while (true) {
            if ($this->closed) {
                throw new ResolverClosed();
            }

            $this->inherit();
            $now = (float) $this->clock->now()->format('U.u');
            $kept = $this->connections[$server] ?? null;

            if ($kept instanceof Connection) {
                $line = spl_object_id($kept);

                if (isset($this->waiting[$line]) || $now - $this->used[$line] < self::IDLE) {
                    $this->used[$line] = $now;

                    return $kept;
                }

                $this->forget($server, $kept);
            }

            $connecting = $this->connecting[$server] ?? null;

            if (!$connecting instanceof Condition) {
                $this->connect($server, $address, $port, $until);
            } elseif (!$connecting->wait(self::left($until))) {
                return null;
            }
        }
    }

    private function inherit(): void
    {
        $process = Process::id();

        if ($process === $this->process) {
            return;
        }

        foreach ($this->connections as $connection) {
            $line = spl_object_id($connection);
            Inherited::$held[] = $connection;
            unset($this->used[$line]);

            if (!isset($this->waiting[$line])) {
                unset($this->buffers[$line], $this->answered[$line]);
            }
        }

        $this->connections = [];
        $this->connecting = [];
        $this->process = $process;
    }

    private function connect(string $server, string $address, int $port, int $until): void
    {
        $process = $this->process;
        $connecting = $this->connecting[$server] = new Condition();

        try {
            $made = Tcp::connect($address, $port, timeout: self::left($until));
        } finally {
            $this->release($server, $connecting);
        }

        if (Process::id() !== $process) {
            Inherited::$held[] = $made;

            return;
        }

        if ($this->closed) {
            $made->close();

            return;
        }

        $line = spl_object_id($made);
        $this->connections[$server] = $made;
        $this->buffers[$line] = '';
        $this->used[$line] = (float) $this->clock->now()->format('U.u');
    }

    private function release(string $server, Condition $connecting): void
    {
        if (($this->connecting[$server] ?? null) === $connecting) {
            unset($this->connecting[$server]);
        }

        $connecting->wakeAll();
    }

    private function converse(string $server, Connection $connection, int $id, string $query, int $until, bool $again): string|false|null
    {
        $line = spl_object_id($connection);
        $wire = $id;

        while (isset($this->waiting[$line][$wire])) {
            $wire = random_int(0, 65_535);
        }

        $mine = $this->waiting[$line][$wire] = new Condition();

        try {
            try {
                $connection->write(pack('nn', strlen($query), $wire) . substr($query, 2), self::left($until));

                while (!$this->closed) {
                    $reply = $this->replies[$line][$wire] ?? null;

                    if ($reply !== null) {
                        return pack('n', $id) . substr($reply, 2);
                    }

                    if (isset($this->ended[$line])) {
                        break;
                    }

                    $left = $until - hrtime(true);

                    if ($left <= 0) {
                        return null;
                    }

                    if (isset($this->reading[$line])) {
                        if (!$mine->wait($left / 1_000_000_000)) {
                            return null;
                        }

                        continue;
                    }

                    $this->reading[$line] = true;

                    try {
                        $bytes = $connection->read(65_536, $left / 1_000_000_000);
                    } finally {
                        unset($this->reading[$line]);
                    }

                    if ($bytes === null) {
                        return null;
                    }

                    if ($bytes === '') {
                        break;
                    }

                    $this->take($line, $bytes);
                }
            } catch (ConnectionLost|SocketClosed) {
            }

            if ($this->closed) {
                throw new ResolverClosed();
            }

            $this->lose($server, $connection);

            if ($again && $this->ended[$line]) {
                return false;
            }

            throw new Lost();
        } finally {
            $this->leave($line, $wire);
        }
    }

    private function take(int $line, string $bytes): void
    {
        $buffer = ($this->buffers[$line] ?? '') . $bytes;
        $length = strlen($buffer);
        $offset = 0;

        while ($length - $offset >= 2 && $length - $offset - 2 >= ($size = (ord($buffer[$offset]) << 8) | ord($buffer[$offset + 1]))) {
            $wire = $size < 2 ? -1 : (ord($buffer[$offset + 2]) << 8) | ord($buffer[$offset + 3]);
            $waiter = $this->waiting[$line][$wire] ?? null;

            if ($waiter instanceof Condition && !isset($this->replies[$line][$wire])) {
                $this->replies[$line][$wire] = substr($buffer, $offset + 2, $size);
                $this->answered[$line] = true;
                $waiter->wake();
            }

            $offset += 2 + $size;
        }

        $this->buffers[$line] = substr($buffer, $offset);
    }

    private function lose(string $server, Connection $connection): void
    {
        $line = spl_object_id($connection);

        if (isset($this->ended[$line])) {
            return;
        }

        $this->ended[$line] = isset($this->answered[$line]) && $this->buffers[$line] === '';
        $this->forget($server, $connection);

        foreach ($this->waiting[$line] as $waiter) {
            $waiter->wake();
        }
    }

    private function forget(string $server, Connection $connection): void
    {
        $line = spl_object_id($connection);
        unset($this->buffers[$line], $this->used[$line], $this->answered[$line]);

        if (($this->connections[$server] ?? null) === $connection) {
            unset($this->connections[$server]);
            $connection->close();
        }
    }

    private function leave(int $line, int $wire): void
    {
        unset($this->waiting[$line][$wire], $this->replies[$line][$wire]);

        if ($this->waiting[$line] === []) {
            unset($this->waiting[$line], $this->replies[$line], $this->ended[$line]);

            if (!isset($this->used[$line])) {
                unset($this->buffers[$line], $this->answered[$line]);
            }

            return;
        }

        if (isset($this->reading[$line])) {
            return;
        }

        foreach ($this->waiting[$line] as $other => $waiter) {
            if (!isset($this->replies[$line][$other])) {
                $waiter->wake();

                return;
            }
        }
    }

    private static function left(int $until): float
    {
        return max(0, $until - hrtime(true)) / 1_000_000_000;
    }
}
