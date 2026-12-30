<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Closure;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Unix;
use PsrComponents\Async\Semaphore;
use PsrComponents\Dns\Exceptions\ResolverClosed;
use PsrComponents\Dns\Record\Aaaa;
use PsrComponents\Dns\RecordInterface;

/** @internal */
final class ServiceSocket
{
    private bool $closed = false;

    /** @var array<int, Connection> */
    private array $open = [];

    private readonly Semaphore $permits;

    /** @param Closure(): float $serverTimeout */
    public function __construct(private readonly string $service, private readonly string $path, private readonly Closure $serverTimeout, int $limit)
    {
        $this->permits = new Semaphore($limit);
    }

    /**
     * @template T
     *
     * @param Closure(Connection, int): T $read
     *
     * @return array{T, float, float}
     */
    public function exchange(string $request, Closure $read, Trace $trace): array
    {
        return $this->permits->hold(fn(): array => $this->turn($request, $read, $trace));
    }

    public function close(): void
    {
        $this->closed = true;

        foreach ($this->open as $connection) {
            $connection->close();
        }

        $this->open = [];
    }

    public static function zone(RecordInterface $record, int $index): RecordInterface
    {
        return $record instanceof Aaaa ? new Aaaa($record->name, 28, $record->ttl, $record->data, Config::zoned($record->data, $index)) : $record;
    }

    /**
     * @template T
     *
     * @param Closure(Connection, int): T $read
     *
     * @return array{T, float, float}
     */
    private function turn(string $request, Closure $read, Trace $trace): array
    {
        if ($this->closed) {
            throw new ResolverClosed();
        }

        $began = hrtime(true);
        $seconds = ($this->serverTimeout)();
        $until = $began + (int) ($seconds * 1_000_000_000.0);

        try {
            $connection = Unix::connect($this->path, 0);
            $line = spl_object_id($connection);
            $this->open[$line] = $connection;

            try {
                $connection->write($request, 0);
                $result = $read($connection, $until);
            } finally {
                unset($this->open[$line]);
                $connection->close();
            }
        } catch (ConnectFailed|ConnectionLost|SocketClosed|DescriptorLimit|InvalidOption|TimedOut $failed) {
            if ($this->closed) {
                throw new ResolverClosed();
            }

            throw new Unusable($this->service, \sprintf('its socket at %s failed: %s', Text::shown($this->path), Text::shown($failed->getMessage())));
        } catch (Cancelled $cancelled) {
            $trace->add($this->path, Trace::CUT);

            throw $cancelled;
        }

        return [$result, $seconds, (hrtime(true) - $began) / 1_000_000_000];
    }
}
