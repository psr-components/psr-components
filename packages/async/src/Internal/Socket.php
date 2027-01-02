<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Net\TlsInfo;

/** @internal */
final class Socket
{
    public const int CHUNK = 262_144;

    public const int RECORD = 16_384;

    public bool $closed = false;

    public bool $ended = false;

    public bool $lost = false;

    public bool $gone = false;

    public bool $cut = false;

    public bool $narrowed = false;

    public int $waitsFirst = 0;

    public int $backoff = 0;

    public int $reportedIn = -1;

    public string $owed = '';

    public ?Strand $reading = null;

    public ?Strand $writing = null;

    public readonly Queue $readers;

    public readonly Queue $writers;

    public ?TlsInfo $tls = null;

    public ?string $path = null;

    public int $maker = 0;

    public ?string $made = null;

    public \Socket|false|null $imported = null;

    public bool $received = false;

    /** @param resource|null $stream */
    public function __construct(
        public readonly Duplex $via,
        public mixed $stream,
        public readonly string $local,
        public readonly ?string $remote,
        public readonly bool $clocked = false,
    ) {
        $this->readers = new Queue();
        $this->writers = new Queue();
    }

    public function __destruct()
    {
        $this->close();
    }

    public static function deadline(?int $nanoseconds, ?Loop $clock = null): ?int
    {
        if ($nanoseconds === null || $nanoseconds === 0) {
            return $nanoseconds;
        }

        return Loop::after($clock instanceof Loop ? $clock->now() : hrtime(true), $nanoseconds);
    }

    public function free(bool $write): bool
    {
        if ($this->closed) {
            throw new SocketClosed();
        }

        return $write
            ? !$this->writing instanceof Strand && !$this->writers->head instanceof Waiter
            : !$this->reading instanceof Strand && !$this->readers->head instanceof Waiter;
    }

    public function begin(Strand $strand, bool $write, ?int $until, ?Queue $or = null): bool
    {
        $free = $this->free($write);

        if ($until === 0) {
            if (!$free) {
                return false;
            }

            if ($write) {
                $this->writing = $strand;
            } else {
                $this->reading = $strand;
            }

            return true;
        }

        if ($strand->cancelled) {
            throw new Cancelled();
        }

        $loop = $strand->loop;

        if ($free) {
            if ($write) {
                $this->writing = $strand;
            } else {
                $this->reading = $strand;
            }

            if (--$loop->budget > 0) {
                return true;
            }
        }

        $held = false;

        try {
            if (!$free) {
                if (!$this->await($strand, $write ? $this->writers : $this->readers, $until, $or)) {
                    $this->ensureOpen();

                    return false;
                }

                --$loop->budget;
            } else {
                $loop->pass();
            }

            $this->ensureOpen();

            $held = true;

            return true;
        } finally {
            if (!$held && ($write ? $this->writing : $this->reading) === $strand) {
                $this->end($write);
            }
        }
    }

    public function end(bool $write): void
    {
        $queue = $write ? $this->writers : $this->readers;

        if (!$queue->head instanceof Waiter) {
            if ($write) {
                $this->writing = null;
            } else {
                $this->reading = null;
            }

            return;
        }

        while (($turn = $queue->shift()) instanceof Turn) {
            $next = $turn->strand;

            if ($next->state === Strand::WAITING) {
                $this->hold($write, $next);
                $next->loop->wake($next, $this);

                return;
            }
        }

        if ($write) {
            $this->writing = null;
        } else {
            $this->reading = null;
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        foreach ([$this->reading, $this->writing] as $strand) {
            if ($strand instanceof Strand) {
                $strand->loop->fail($strand, new SocketClosed());
            }
        }

        foreach ([$this->readers, $this->writers] as $queue) {
            while (($turn = $queue->shift()) instanceof Turn) {
                $turn->strand->loop->fail($turn->strand, new SocketClosed());
            }
        }

        $this->via->close($this);
    }

    private function await(Strand $strand, Queue $queue, ?int $until, ?Queue $or): bool
    {
        $loop = $strand->loop;

        if ($until !== null && $until <= ($this->clocked ? $loop->now() : hrtime(true))) {
            return false;
        }

        $turn = new Turn($strand);
        $queue->push($turn);

        try {
            if ($until === null) {
                return $loop->park($or) === $this;
            }

            return ($this->clocked ? $loop->parkUntil($or, $until) : $loop->park($or, $until - hrtime(true))) === $this;
        } finally {
            $queue->remove($turn);
        }
    }

    private function ensureOpen(): void
    {
        if ($this->closed) {
            throw new SocketClosed();
        }
    }

    private function hold(bool $write, ?Strand $strand): void
    {
        if ($write) {
            $this->writing = $strand;
        } else {
            $this->reading = $strand;
        }
    }
}
