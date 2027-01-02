<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use Override;
use PsrComponents\Async\Backend;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Internal\Driver;
use PsrComponents\Async\Internal\Endpoint;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Operations;
use PsrComponents\Async\Internal\PollDriver;
use PsrComponents\Async\Internal\SelectDriver;
use PsrComponents\Async\Internal\Socket;
use PsrComponents\Async\Internal\Strand;
use PsrComponents\Async\Internal\StreamOperations;

final class Scripted implements Driver
{
    /** @var list<?int> */
    public static array $waits = [];

    private ?ScriptedOperations $operations = null;

    /** @param array<string, Closure(Strand, Endpoint, ?int, Operations): ?Socket> $script */
    public function __construct(private readonly Driver $inner, private readonly array $script = [], private readonly ?Closure $waiting = null)
    {
        self::$waits = [];
    }

    /**
     * @param array<string, Closure(Strand, Endpoint, ?int, Operations): ?Socket> $script
     * @return array<string, array{Closure(Closure): mixed}>
     */
    public static function runners(array $script = []): array
    {
        return [
            'scripted select' => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, new self(new SelectDriver(), $script), Backend::Select)->run($main)],
            'scripted poll' => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, new self(new PollDriver(), $script), Backend::Poll)->run($main)],
        ];
    }

    /** @return Closure(Strand, Endpoint, ?int, Operations): ?Socket */
    public static function dead(): Closure
    {
        return static function (Strand $strand, Endpoint $to, ?int $until): ?Socket {
            if ($until !== 0) {
                $strand->loop->park(null, $until === null ? null : max(1, $until - hrtime(true)));
            }

            return null;
        };
    }

    /** @return Closure(Strand, Endpoint, ?int, Operations): ?Socket */
    public static function refuses(string $answer): Closure
    {
        return static fn(Strand $strand, Endpoint $to): never => throw new ConnectFailed($to->port, [$to->address => $answer]);
    }

    /** @return Closure(Strand, Endpoint, ?int, Operations): ?Socket */
    public static function after(float $seconds, string $address): Closure
    {
        return static function (Strand $strand, Endpoint $to, ?int $until, Operations $inner) use ($seconds, $address): ?Socket {
            $delay = (int) round($seconds * 1_000_000_000);

            if ($until === 0) {
                return null;
            }

            if ($until !== null && $until - hrtime(true) <= $delay) {
                $strand->loop->park(null, max(1, $until - hrtime(true)));

                return null;
            }

            $strand->loop->park(null, $delay);

            return $inner->connect($strand, Endpoint::tcp($address, (int) $to->port, 'address'), $until);
        };
    }

    /** @return Closure(Strand, Endpoint, ?int, Operations): ?Socket */
    public static function instant(): Closure
    {
        return static function (): Socket {
            [$near] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

            return new StreamOperations()->adopt($near);
        };
    }

    /**
     * @param Closure(Strand, Endpoint, ?int, Operations): ?Socket $script
     * @return Closure(Strand, Endpoint, ?int, Operations): ?Socket
     */
    public static function noting(Closure $script, int &$cancelled): Closure
    {
        return static function (Strand $strand, Endpoint $to, ?int $until, Operations $inner) use ($script, &$cancelled): ?Socket {
            try {
                return $script($strand, $to, $until, $inner);
            } catch (Cancelled $error) {
                ++$cancelled;

                throw $error;
            }
        };
    }

    /** @return non-empty-list<Endpoint> */
    public static function endpoints(int $port, string $address, string ...$more): array
    {
        return array_map(static fn(string $each): Endpoint => Endpoint::tcp($each, $port, 'address'), [$address, ...array_values($more)]);
    }

    #[Override]
    public function watch(mixed $stream, bool $write, object $waiter, bool $blocked = false): void
    {
        $this->inner->watch($stream, $write, $waiter, $blocked);
    }

    #[Override]
    public function unwatch(mixed $stream, bool $write, object $waiter): void
    {
        $this->inner->unwatch($stream, $write, $waiter);
    }

    #[Override]
    public function watching(): int
    {
        return $this->inner->watching();
    }

    #[Override]
    public function readable(mixed $stream): ?bool
    {
        return $this->inner->readable($stream);
    }

    #[Override]
    public function flagged(mixed $stream): ?bool
    {
        return $this->inner->flagged($stream);
    }

    #[Override]
    public function wait(?int $nanoseconds): array
    {
        self::$waits[] = $nanoseconds;

        if ($this->waiting instanceof Closure) {
            ($this->waiting)($nanoseconds);
        }

        return $this->inner->wait($nanoseconds);
    }

    #[Override]
    public function operations(): Operations
    {
        return $this->operations ??= new ScriptedOperations($this->inner->operations(), $this->script);
    }
}
