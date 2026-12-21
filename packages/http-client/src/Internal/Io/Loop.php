<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Closure;
use Fiber;
use FiberError;
use LogicException;
use Override;
use PsrComponents\Clock\Scheduler;
use PsrComponents\Clock\Waiting;
use PsrComponents\Http\Client\Internal\Abandoned;
use PsrComponents\Http\Client\NetworkFailure;
use Throwable;
use WeakMap;

/**
 * @internal
 */
final class Loop implements Scheduler
{
    private const int SPARE = 32;

    private static ?self $active = null;

    /**
     * @psalm-var list<Fiber>
     * @phpstan-var list<Fiber<mixed, mixed, mixed, mixed>>
     */
    private static array $spare = [];

    /** @var array<int, Task> */
    private array $tasks = [];

    /**
     * @psalm-var array<int, array{Fiber, resource|closed-resource, bool, Deadline}>
     * @phpstan-var array<int, array{Fiber<mixed, mixed, mixed, mixed>, resource|closed-resource, bool, Deadline}>
     */
    private array $waiting = [];

    /**
     * @psalm-var array<int, array{Fiber, int}>
     * @phpstan-var array<int, array{Fiber<mixed, mixed, mixed, mixed>, int}>
     */
    private array $timers = [];

    /**
     * @psalm-var array<int, array{Fiber, ?Deadline}>
     * @phpstan-var array<int, array{Fiber<mixed, mixed, mixed, mixed>, ?Deadline}>
     */
    private array $parked = [];

    /**
     * @psalm-var array<int, Fiber>
     * @phpstan-var array<int, Fiber<mixed, mixed, mixed, mixed>>
     */
    private array $ready = [];

    /** @var array<int, true> */
    private array $cancelled = [];

    /**
     * @psalm-var WeakMap<Fiber, true>
     * @phpstan-var WeakMap<Fiber<mixed, mixed, mixed, mixed>, true>
     */
    private WeakMap $fibers;

    public function __construct(private readonly Poller $poller = new SelectPoller())
    {
        $this->fibers = new WeakMap();
    }

    public static function active(): ?self
    {
        return self::$active;
    }

    public static function running(): self
    {
        return self::$active ?? throw new LogicException('A loop wait runs only inside Loop::run().');
    }

    /**
     * @template T
     * @param Closure(): T $task
     * @return T
     */
    public function run(Closure $task): mixed
    {
        return Waiting::within($this, fn(): mixed => $this->drive($task));
    }

    /**
     * @template T
     * @param Closure(): T $task
     * @return T
     */
    private function drive(Closure $task): mixed
    {
        $previous = self::$active;
        self::$active = $this;

        try {
            $main = $this->spawn($task);

            while (!$main->done) {
                $this->tick();
            }

            /** @var T $result */
            $result = $main->result;

            return $result;
        } catch (Throwable $error) {
            $this->abandonAll();

            throw $error;
        } finally {
            self::$active = $previous;
        }
    }

    public function spawn(Closure $task): Task
    {
        $fiber = array_pop(self::$spare);
        $fiber = $fiber instanceof Fiber && $fiber->isSuspended() ? $fiber : self::worker();
        $spawned = new Task($fiber, $task);
        $this->fibers[$fiber] = true;
        $this->tasks[spl_object_id($fiber)] = $spawned;
        $this->step($fiber, $fiber->isStarted() ? static fn(): mixed => $fiber->resume($spawned) : static fn(): mixed => $fiber->start($spawned));

        return $spawned;
    }

    /**
     * @psalm-param Fiber $fiber
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
     */
    #[Override]
    public function owns(Fiber $fiber): bool
    {
        return isset($this->fibers[$fiber]);
    }

    /** @param resource $socket */
    public function readable($socket, Deadline $deadline): void
    {
        $this->await($socket, false, $deadline);
    }

    /** @param resource $socket */
    public function writable($socket, Deadline $deadline): void
    {
        $this->await($socket, true, $deadline);
    }

    #[Override]
    public function sleep(float|int $seconds): void
    {
        $fiber = self::current();
        $this->timers[spl_object_id($fiber)] = [$fiber, hrtime(true) + (int) round(max(0.0, (float) $seconds) * 1e9)];
        Fiber::suspend();
    }

    public function share(): void
    {
        $fiber = Fiber::getCurrent();

        if ($fiber instanceof Fiber && count($this->tasks) > 1 && isset($this->tasks[spl_object_id($fiber)])) {
            $this->ready[spl_object_id($fiber)] = $fiber;
            Fiber::suspend();
        }
    }

    #[Override]
    public function pass(): void
    {
        $fiber = self::current();
        $this->ready[spl_object_id($fiber)] = $fiber;
        Fiber::suspend();
    }

    public function park(?Deadline $deadline = null): bool
    {
        $fiber = self::current();
        $this->parked[spl_object_id($fiber)] = [$fiber, $deadline];

        return Fiber::suspend() === true;
    }

    /**
     * @psalm-param Fiber $fiber
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
     */
    public function cancel(Fiber $fiber): void
    {
        $id = spl_object_id($fiber);
        unset($this->waiting[$id], $this->timers[$id], $this->parked[$id], $this->ready[$id], $this->tasks[$id]);
        $this->cancelled[$id] = true;
    }

    /**
     * @psalm-param Fiber $fiber
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
     */
    public function wake(Fiber $fiber): void
    {
        $id = spl_object_id($fiber);

        if (isset($this->parked[$id])) {
            unset($this->parked[$id]);
            $this->ready[$id] = $fiber;
        }
    }

    /**
     * @psalm-param Fiber $fiber
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
     */
    public function interrupt(Fiber $fiber): void
    {
        $id = spl_object_id($fiber);

        if (isset($this->waiting[$id])) {
            unset($this->waiting[$id]);
            $this->ready[$id] = $fiber;
        }
    }

    /**
     * @psalm-return Fiber
     * @phpstan-return Fiber<mixed, mixed, mixed, mixed>
     */
    private static function current(): Fiber
    {
        return Fiber::getCurrent() ?? throw new LogicException('A loop wait runs only inside Loop::run().');
    }

    /** @param resource $socket */
    private function await($socket, bool $write, Deadline $deadline): void
    {
        $fiber = self::current();
        $this->waiting[spl_object_id($fiber)] = [$fiber, $socket, $write, $deadline];

        if (Fiber::suspend() !== true) {
            throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
        }
    }

    private function tick(): void
    {
        $read = [];
        $write = [];
        $timeout = $this->ready === [] ? null : 0.0;

        foreach ($this->waiting as $id => [$fiber, $socket, $forWrite, $deadline]) {
            if (!\is_resource($socket)) {
                unset($this->waiting[$id]);
                $this->ready[$id] = $fiber;
                $timeout = 0.0;

                continue;
            }

            $forWrite ? $write[] = $socket : $read[] = $socket;
            $timeout = self::sooner($timeout, $deadline->remaining());
        }

        $now = hrtime(true);

        foreach ($this->timers as [, $due]) {
            $timeout = self::sooner($timeout, (float) max(0, $due - $now) / 1e9);
        }

        foreach ($this->parked as [, $deadline]) {
            if ($deadline instanceof Deadline) {
                $timeout = self::sooner($timeout, $deadline->remaining());
            }
        }

        if ($read === [] && $write === []) {
            if ($timeout === null) {
                throw new LogicException('A Fiber is parked on the loop with nothing left to wake it.');
            }

            if ($timeout > 0.0) {
                usleep((int) ceil($timeout * 1e6));
            }

            $readable = [];
            $writable = [];
        } else {
            [$readable, $writable] = $this->poller->wait($read, $write, $timeout);
        }

        $resume = [];

        foreach ($this->waiting as $id => [$fiber, $socket, $forWrite, $deadline]) {
            $ready = in_array($socket, $forWrite ? $writable : $readable, true);

            if ($ready || $deadline->passed()) {
                unset($this->waiting[$id]);
                $resume[] = [$fiber, $ready];
            }
        }

        $now = hrtime(true);

        foreach ($this->timers as $id => [$fiber, $due]) {
            if ($due <= $now) {
                unset($this->timers[$id]);
                $resume[] = [$fiber, true];
            }
        }

        foreach ($this->parked as $id => [$fiber, $deadline]) {
            if ($deadline instanceof Deadline && $deadline->passed()) {
                unset($this->parked[$id]);
                $resume[] = [$fiber, false];
            }
        }

        foreach ($this->ready as $fiber) {
            $resume[] = [$fiber, true];
        }

        $this->ready = [];
        $this->cancelled = [];

        foreach ($resume as [$fiber, $value]) {
            if (isset($this->cancelled[spl_object_id($fiber)])) {
                continue;
            }

            $this->step($fiber, static fn(): mixed => $fiber->resume($value));
        }
    }

    /**
     * @psalm-param Fiber $fiber
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
     * @param Closure(): mixed $go
     */
    private function step(Fiber $fiber, Closure $go): void
    {
        if ($go() === Signal::Finished) {
            $this->retire($fiber);

            return;
        }

        if (!$fiber->isSuspended()) {
            return;
        }

        $id = spl_object_id($fiber);

        if (isset($this->waiting[$id]) || isset($this->timers[$id]) || isset($this->parked[$id]) || isset($this->ready[$id])) {
            return;
        }

        throw new ForeignSuspension($fiber);
    }

    /**
     * @psalm-return Fiber
     * @phpstan-return Fiber<mixed, mixed, mixed, mixed>
     */
    private static function worker(): Fiber
    {
        return new Fiber(static function (Task $task): void {
            for (;;) {
                $task->run();
                unset($task);

                try {
                    $task = self::next(Fiber::suspend(Signal::Finished));
                } catch (FiberError) {
                    return;
                }
            }
        });
    }

    private static function next(mixed $resumed): Task
    {
        return $resumed instanceof Task ? $resumed : throw new LogicException('A Fiber the loop keeps for reuse was resumed from outside the loop. Do not resume a Fiber taken from Fiber::getCurrent() inside a request.');
    }

    /**
     * @psalm-param Fiber $fiber
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
     */
    private function retire(Fiber $fiber): void
    {
        unset($this->tasks[spl_object_id($fiber)], $this->fibers[$fiber]);

        if (count(self::$spare) < self::SPARE) {
            self::$spare[] = $fiber;
        }
    }

    private function abandonAll(): void
    {
        $this->tasks = [];

        for ($round = 0; $round < 8; ++$round) {
            $fibers = [];

            foreach ([...$this->waiting, ...$this->timers, ...$this->parked] as [$fiber]) {
                $fibers[] = $fiber;
            }

            $fibers = [...$fibers, ...array_values($this->ready)];

            if ($fibers === []) {
                return;
            }

            $this->waiting = [];
            $this->timers = [];
            $this->parked = [];
            $this->ready = [];

            foreach ($fibers as $fiber) {
                try {
                    $fiber->throw(new Abandoned('The loop stopped.'));
                } catch (Throwable) {
                }
            }
        }

        $this->waiting = [];
        $this->timers = [];
        $this->parked = [];
        $this->ready = [];
        $this->tasks = [];
    }

    private static function sooner(?float $timeout, float $seconds): float
    {
        return $timeout === null ? $seconds : min($timeout, $seconds);
    }
}
