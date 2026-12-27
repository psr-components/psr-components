<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Closure;
use DateTimeInterface;
use Exception;
use Fiber;
use FiberError;
use LogicException;
use Override;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use PsrComponents\Async\Backend;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\Deadlock;
use PsrComponents\Async\Exceptions\FiberLimit;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Clock\Scheduler;
use PsrComponents\Clock\VirtualClock;
use PsrComponents\Clock\Waiting;
use ReflectionFiber;
use ReflectionFunction;
use Throwable;

/** @internal */
final class Loop implements Scheduler
{
    public const int SPARE = 64;

    public const int PROBE = 4_096;

    public const string MAPPINGS = '/proc/sys/vm/max_map_count';

    public const int BUDGET = 128;

    private const int LATEST = 9_223_372_036_854_775_000;

    private const string STALLED = 'A task ran for {seconds} seconds without suspending; its closure is defined at {file}:{line}.';

    private static ?Strand $current = null;

    private static ?self $default = null;

    private static int $dying = 0;

    /**
     * @psalm-var list<Fiber>
     * @phpstan-var list<Fiber<mixed, mixed, mixed, mixed>>
     */
    private static array $spare = [];

    private static int $alive = 0;

    private static int $unstarted = 0;

    private static int $cap = self::PROBE;

    private static ?int $capacity = null;

    private static string $mappings = self::MAPPINGS;

    private static ?Closure $worker = null;

    private static bool $idle = false;

    /** @var list<Strand> */
    private array $ready = [];

    /** @var list<array{LoggerInterface, string, string, array<string, mixed>}> */
    private array $pending = [];

    private ?self $outer = null;

    private ?Timers $timers = null;

    private ?Timers $bounds = null;

    private bool $driving = false;

    private int $budget = self::BUDGET;

    private ?Deadlock $deadlock = null;

    private bool $announced = false;

    private bool $measured = true;

    private bool $nested = false;

    private int $leading = 0;

    private bool $polled = false;

    private bool $final = false;

    private ?Throwable $fault = null;

    private readonly ?VirtualClock $virtual;

    private readonly int $origin;

    public readonly Backend $backend;

    public function __construct(
        private readonly ?ClockInterface $clock,
        public readonly ?LoggerInterface $logger,
        public readonly int $stall,
        private ?Driver $driver = null,
        ?Backend $backend = null,
    ) {
        $this->backend = $backend ?? Drivers::detect();
        $this->virtual = $clock instanceof VirtualClock ? $clock : null;
        $this->origin = $this->virtual instanceof VirtualClock ? self::microseconds($this->virtual->now()) : 0;
    }

    public static function strand(): ?Strand
    {
        $strand = self::$current;

        if (!$strand instanceof Strand) {
            return null;
        }

        $fiber = Fiber::getCurrent();

        if ($strand->fiber === $fiber) {
            return $strand;
        }

        return $fiber instanceof Fiber && spl_object_id($fiber) === self::$dying ? $strand : null;
    }

    /**
     * @template T
     * @param Closure(): T $call
     * @return T
     */
    public static function outside(Closure $call): mixed
    {
        return (self::$default ??= new self(null, null, 100_000_000))->run($call);
    }

    /** @internal */
    public static function drain(): void
    {
        self::$spare = [];
    }

    /**
     * @template T
     * @param Closure(): T $main
     * @return T
     */
    public function run(Closure $main): mixed
    {
        if ($this->driving) {
            $nested = new self($this->clock, $this->logger, $this->stall, backend: $this->backend);
            $nested->announced = true;
            $nested->nested = true;

            return $nested->run($main);
        }

        $running = self::$current;
        $outer = $running instanceof Strand ? $running->loop->outer ?? $running->loop : null;

        if (!$this->announced) {
            $this->announced = true;
            $message = 'The async runtime uses the {backend} backend.';
            $context = ['backend' => strtolower($this->backend->name)];

            if ($outer instanceof self && $this->logger instanceof LoggerInterface) {
                $outer->pending[] = [$this->logger, LogLevel::DEBUG, $message, $context];
            } else {
                $this->log(LogLevel::DEBUG, $message, $context);
            }
        }

        if (self::$alive + self::$unstarted >= self::$cap) {
            self::admit();
        }

        $root = new Strand($this, $main);
        self::$current = null;
        $this->measured = !$running instanceof Strand && !$this->nested;
        $this->outer = $outer;
        $this->driving = true;

        try {
            Waiting::within($this, function () use ($root): void {
                try {
                    $this->drive($root);
                } catch (Throwable $exception) {
                    $this->discard($root);

                    throw $exception;
                } finally {
                    if (!$root->done) {
                        $this->discard($root);
                    }
                }
            });
        } finally {
            $this->outer = null;
            $this->driving = false;
            self::$current = $running;

            if ($this->pending !== []) {
                $this->report();
            }
        }

        $deadlock = $this->deadlock;

        if ($deadlock instanceof Deadlock) {
            $this->deadlock = null;

            throw $deadlock;
        }

        if ($root->error instanceof Throwable) {
            throw $root->error;
        }

        /** @var T $result */
        $result = $root->result;

        return $result;
    }

    public function start(Frame $home, Closure $work, bool $eager = false): Strand
    {
        if (self::$alive + self::$unstarted >= self::$cap) {
            self::admit();
        }

        ++self::$unstarted;
        $strand = new Strand($this, $work, $home);
        $first = $home->firstChild;

        if ($first instanceof Strand) {
            $strand->nextSibling = $first;
            $first->previousSibling = $strand;
        }

        $home->firstChild = $strand;
        ++$home->children;
        $strand->halted = $home->cancelled;
        $strand->cancelled = $home->cancelled;

        if ($eager) {
            $current = self::$current;
            $fiber = Fiber::getCurrent();

            if ($fiber instanceof Fiber && $current instanceof Strand && $current->fiber === $fiber && $current->loop === $this) {
                $this->lead($strand);

                return $strand;
            }
        }

        $this->ready[] = $strand;

        return $strand;
    }

    public function inline(Strand $strand): void
    {
        --self::$unstarted;
        $strand->cancel();
        $strand->run();
    }

    public function drop(Throwable $error): void
    {
        if ($this->logger instanceof LoggerInterface) {
            $loop = $this->outer ?? $this;
            $loop->pending[] = [$this->logger, LogLevel::WARNING, 'A scope dropped {class} while it unwound: {message}', [
                'class' => $error::class,
                'message' => $error->getMessage(),
                'exception' => $error,
            ]];
        }
    }

    public function park(?Queue $queue = null, ?int $nanoseconds = null): mixed
    {
        $strand = self::$current ?? throw new LogicException('Only a running task can park; call park() from inside Runtime::run().');

        if ($strand->cancelled) {
            throw new Cancelled();
        }

        if ($strand->deadlines > 0) {
            $this->arm($strand);
        }

        if ($nanoseconds !== null) {
            $timers = $this->virtual instanceof VirtualClock ? ($this->bounds ??= new Timers()) : ($this->timers ??= new Timers());
            $timers->set($strand, self::after(hrtime(true), $nanoseconds));
        }

        $queue?->push($strand);
        $strand->state = Strand::WAITING;
        Fiber::suspend();
        $strand->state = Strand::RUNNING;
        $failure = $strand->failure;

        if ($failure instanceof Throwable) {
            $strand->failure = null;

            throw $failure;
        }

        try {
            return $strand->value;
        } finally {
            $strand->value = null;
        }
    }

    private function linger(Strand $strand, Driver $driver, ?int $nanoseconds, ?Queue $or): mixed
    {
        $due = $nanoseconds === null ? null : self::after(hrtime(true), $nanoseconds);
        $timers = $this->timers ??= new Timers();
        $order = $timers->order();
        $or?->push($strand);
        $strand->state = Strand::WAITING;

        do {
            $timeout = $due === null ? null : $due - (int) hrtime(true);

            if ($timeout !== null && $timeout <= 0) {
                $this->poll(0);
                $this->wake($strand);

                break;
            }

            try {
                $woken = $driver->wait($timeout);
            } catch (Throwable $error) {
                $this->fault = $error;

                break;
            }

            if ($woken !== []) {
                $strand->stream = null;

                if ($this->ready === [] && $this->pending === [] && $timers->count() === 0) {
                    $strand->queue?->remove($strand);
                    $strand->state = Strand::RUNNING;
                    $this->budget = self::BUDGET;

                    return true;
                }

                $this->wake($strand, true);

                break;
            }
        } while ($this->ready === [] && $this->pending === [] && $timers->count() === 0 && $driver->watching() === 1);

        if ($strand->state === Strand::READY && $this->ready === [$strand] && $this->pending === [] && $timers->count() === 0) {
            $this->ready = [];
            $this->budget = self::BUDGET;
        } else {
            if ($strand->state === Strand::WAITING && $due !== null) {
                $timers->set($strand, $due, $order);
            }

            $this->polled = $this->ready !== [];

            Fiber::suspend();
        }

        $strand->state = Strand::RUNNING;
        $failure = $strand->failure;

        if ($failure instanceof Throwable) {
            $strand->failure = null;

            throw $failure;
        }

        try {
            return $strand->value;
        } finally {
            $strand->value = null;
        }
    }

    public function join(Strand $strand): void
    {
        if ($strand->deadlines > 0) {
            $this->arm($strand);
        }

        $strand->state = Strand::WAITING;
        Fiber::suspend();
        $strand->state = Strand::RUNNING;
    }

    public function wake(Strand $strand, mixed $value = null): void
    {
        if ($strand->state === Strand::WAITING) {
            $strand->value = $value;
            $this->schedule($strand);
        }
    }

    public function fail(Strand $strand, Throwable $error): void
    {
        if ($strand->state === Strand::WAITING) {
            $strand->failure = $error;
            $this->schedule($strand);
        }
    }

    public function interrupt(Strand $strand): void
    {
        $state = $strand->state;

        if ($state === Strand::WAITING) {
            $strand->failure = new Cancelled();
            $this->schedule($strand);
        } elseif ($state === Strand::PASSING) {
            $strand->failure = new Cancelled();
        }
    }

    public function deadline(Frame $frame, int $nanoseconds): void
    {
        $frame->due = self::after($this->virtual instanceof VirtualClock ? $this->now() : hrtime(true), $nanoseconds);
        $frame->pending = true;
        ++$frame->owner->deadlines;
    }

    public function clear(Waiter $waiter): void
    {
        $this->timers?->clear($waiter);
    }

    public function tick(): void
    {
        if (--$this->budget > 0) {
            return;
        }

        $this->pass();
    }

    #[Override]
    public function sleep(float|int $seconds): void
    {
        $nanoseconds = Options::nanoseconds('seconds', $seconds);
        $strand = self::$current ?? throw new LogicException('Only a running task can sleep on the loop; call it from inside Runtime::run().');

        if ($strand->cancelled) {
            throw new Cancelled();
        }

        $this->virtual?->record($seconds);

        if ($nanoseconds === 0) {
            $this->pass();

            return;
        }

        if ($strand->deadlines > 0) {
            $this->arm($strand);
        }

        ($this->timers ??= new Timers())->set($strand, self::after($this->now(), $nanoseconds));
        $this->park();
    }

    #[Override]
    public function pass(): void
    {
        $strand = self::$current ?? throw new LogicException('Only a running task can pass; call it from inside Runtime::run().');

        if ($strand->cancelled) {
            throw new Cancelled();
        }

        if ($strand->deadlines > 0) {
            $this->arm($strand);
        }

        $strand->state = Strand::PASSING;
        $this->ready[] = $strand;
        Fiber::suspend();
        $strand->state = Strand::RUNNING;
        $failure = $strand->failure;

        if ($failure instanceof Throwable) {
            $strand->failure = null;

            throw $failure;
        }
    }

    /** @param resource $stream */
    public function ready(mixed $stream, bool $write, ?int $nanoseconds = null, ?Queue $or = null): bool
    {
        $strand = self::$current ?? throw new LogicException('Only a running task can wait for a stream; call it from inside Runtime::run().');
        $driver = $this->driver();
        $driver->watch($stream, $write, $strand);

        if ($strand->cancelled) {
            $driver->unwatch($stream, $write, $strand);

            throw new Cancelled();
        }

        $strand->stream = $stream;
        $strand->writing = $write;

        if ($this->final && $this->ready === [] && $this->leading === 0 && $strand->deadlines === 0 && $this->pending === [] && $driver->watching() === 1 && !$this->virtual instanceof VirtualClock && (!$this->timers instanceof Timers || $this->timers->count() === 0) && (!$this->measured || !$this->logger instanceof LoggerInterface)) {
            return $this->linger($strand, $driver, $nanoseconds, $or) === true;
        }

        return $this->park($or, $nanoseconds) === true;
    }

    /** @param resource $stream */
    public function callback(mixed $stream, bool $write, Closure $callback): void
    {
        $this->driver()->watch($stream, $write, $callback);
    }

    /**
     * @psalm-param Fiber $fiber
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
     */
    #[Override]
    public function owns(Fiber $fiber): bool
    {
        $strand = self::$current;

        return $strand instanceof Strand && $strand->loop === $this && ($strand->fiber === $fiber || spl_object_id($fiber) === self::$dying);
    }

    private function drive(Strand $root): void
    {
        ++self::$unstarted;
        $timed = $this->logger instanceof LoggerInterface && $this->measured;

        for ($first = true; ; $first = false) {
            if ($first) {
                $began = $timed ? hrtime(true) : 0;
                $this->final = true;
                $this->step($root);

                if ($timed && ($elapsed = hrtime(true) - $began) > $this->stall) {
                    $this->stalled($root, $elapsed);
                }

                if ($this->pending !== []) {
                    $this->report();
                }
            } else {
                $ready = $this->ready;
                $this->ready = [];

                $last = count($ready) - 1;

                if (!$timed) {
                    foreach ($ready as $index => $strand) {
                        $this->final = $index === $last;
                        $this->step($strand);

                        if ($this->pending !== []) {
                            $this->report();
                        }
                    }
                } else {
                    foreach ($ready as $index => $strand) {
                        $this->final = $index === $last;
                        $began = hrtime(true);
                        $this->step($strand);
                        $elapsed = hrtime(true) - $began;

                        if ($elapsed > $this->stall) {
                            $this->stalled($strand, $elapsed);
                        }

                        if ($this->pending !== []) {
                            $this->report();
                        }
                    }
                }
            }

            $polled = $this->polled;
            $this->polled = false;

            if ($this->fault instanceof Throwable) {
                $fault = $this->fault;
                $this->fault = null;

                throw $fault;
            }

            if ($root->done) {
                $this->ready = [];

                if ($this->driver instanceof Driver && $this->driver->watching() > 0) {
                    $this->driver = null;
                }

                break;
            }

            $due = null;
            $now = 0;
            $late = [];
            $timers = $this->timers;

            if ($timers instanceof Timers && ($due = $timers->due()) !== null) {
                $now = $this->virtual instanceof VirtualClock ? $this->now() : hrtime(true);

                if ($due <= $now) {
                    while (($waiter = $timers->take($now)) instanceof Waiter) {
                        if ($waiter instanceof Strand) {
                            if ($waiter->stream === null) {
                                $this->wake($waiter);
                            } else {
                                $late[] = $waiter;
                            }
                        } elseif ($waiter instanceof Frame) {
                            $waiter->expire();
                        }
                    }

                    $due = $timers->due();
                }
            }

            $bounds = $this->bounds;

            if ($bounds instanceof Timers && $bounds->count() > 0) {
                $real = hrtime(true);

                while (($waiter = $bounds->take($real)) instanceof Strand) {
                    if ($waiter->stream === null) {
                        $this->wake($waiter);
                    } else {
                        $late[] = $waiter;
                    }
                }
            }

            if ($late !== []) {
                $this->poll(0);

                foreach ($late as $waiter) {
                    $this->wake($waiter);
                }

                continue;
            }

            $watching = $this->driver instanceof Driver && $this->driver->watching() > 0;

            if ($this->ready !== []) {
                if ($watching && !$polled) {
                    $this->poll(0);
                }

                continue;
            }

            if ($this->virtual instanceof VirtualClock) {
                if (!$watching && $due !== null) {
                    $microseconds = intdiv($due - $now + 999, 1_000);
                    $this->virtual->advance(intdiv($microseconds, 1_000_000));
                    $this->virtual->advance(($microseconds % 1_000_000) / 1_000_000);

                    continue;
                }

                $due = $bounds?->due();
                $now = hrtime(true);
            }

            if ($due !== null) {
                $this->poll(max(0, $due - $now));
            } elseif ($watching) {
                $this->poll(null);
            } elseif ($this->deadlock instanceof Deadlock) {
                throw $this->deadlock;
            } else {
                $this->deadlock = $this->deadlocked($root);
            }
        }
    }

    private static function after(int $now, int $nanoseconds): int
    {
        return $nanoseconds < self::LATEST - $now ? $now + $nanoseconds : self::LATEST;
    }

    private function arm(Strand $strand): void
    {
        $frames = [];

        for ($frame = $strand->frame; $frame instanceof Frame; $frame = $frame->outer) {
            if ($frame->pending) {
                $frame->pending = false;
                $frames[] = $frame;
            }
        }

        $strand->deadlines = 0;
        $timers = $this->timers ??= new Timers();

        for ($index = count($frames) - 1; $index >= 0; --$index) {
            $timers->set($frames[$index], $frames[$index]->due);
        }
    }

    private function discard(Strand $root): void
    {
        $this->forget($root);
        $this->release($root);
        $this->ready = [];
        $this->timers = null;
        $this->bounds = null;
        $this->driver = null;
        $this->deadlock = null;
    }

    private function deadlocked(Strand $root): Deadlock
    {
        $waiting = [];
        $strands = [$root];

        while (($strand = array_pop($strands)) instanceof Strand) {
            if ($strand->fiber instanceof Fiber) {
                $waiting[] = self::where($strand->fiber);
            }

            for ($frame = $strand->frame; $frame instanceof Frame; $frame = $frame->outer) {
                for ($child = $frame->firstChild; $child instanceof Strand; $child = $child->nextSibling) {
                    $strands[] = $child;
                }
            }
        }

        $root->cancel();

        return new Deadlock($waiting);
    }

    /**
     * @psalm-param Fiber $fiber
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
     */
    private static function where(Fiber $fiber): string
    {
        $source = dirname(__DIR__) . DIRECTORY_SEPARATOR;
        $innermost = null;

        foreach (new ReflectionFiber($fiber)->getTrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $call) {
            if (!is_array($call) || !isset($call['file'], $call['line']) || !is_string($call['file']) || !is_int($call['line'])) {
                continue;
            }

            $where = $call['file'] . ':' . $call['line'];

            if (!str_starts_with($where, $source)) {
                return $where;
            }

            $innermost ??= $where;
        }

        return $innermost ?? 'an unknown place';
    }

    private function release(Strand $from): void
    {
        $strands = [$from];
        $fibers = [];

        while (($strand = array_pop($strands)) instanceof Strand) {
            $strand->halted = true;
            $strand->cancelled = true;

            if ($strand->fiber instanceof Fiber) {
                $fibers[spl_object_id($strand->fiber)] = $strand;
            }

            for ($frame = $strand->frame; $frame instanceof Frame; $frame = $frame->outer) {
                $frame->closed = true;
                $frame->cancelled = true;

                if ($frame->slot >= 0) {
                    $this->timers?->clear($frame);
                }

                $child = $frame->firstChild;
                $frame->firstChild = null;

                while ($child instanceof Strand) {
                    $next = $child->nextSibling;
                    $this->forget($child);
                    $strands[] = $child;
                    $child = $next;
                }
            }
        }

        $running = self::$current;
        $dying = self::$dying;

        try {
            foreach (array_reverse($fibers, true) as $id => $strand) {
                self::$current = $strand;
                self::$dying = $id;
                $strand->fiber = null;
            }
        } finally {
            self::$current = $running;
            self::$dying = $dying;
        }
    }

    private function forget(Strand $strand): void
    {
        if ($strand->state === Strand::READY && !$strand->done && !$strand->fiber instanceof Fiber) {
            --self::$unstarted;
        }

        $this->detach($strand);
        $strand->previousSibling = null;
        $strand->nextSibling = null;
        $strand->failure = null;
        $strand->error ??= new Cancelled();
        $strand->finish();
    }

    private function detach(Strand $strand): void
    {
        $strand->queue?->remove($strand);

        if ($strand->slot >= 0) {
            if ($this->bounds instanceof Timers) {
                $this->disarm($strand);
            } else {
                $this->timers?->clear($strand);
            }
        }

        $stream = $strand->stream;

        if ($stream !== null) {
            $strand->stream = null;
            $this->driver?->unwatch($stream, $strand->writing, $strand);
        }

        $strand->state = Strand::RUNNING;
    }

    private function step(Strand $strand): void
    {
        if ($strand->done) {
            return;
        }

        $previous = self::$current;
        self::$current = $strand;
        $this->budget = self::BUDGET;

        try {
            $fiber = $strand->fiber;

            if ($fiber instanceof Fiber) {
                $fiber->resume();
            } else {
                --self::$unstarted;

                if (self::$spare !== []) {
                    $fiber = array_pop(self::$spare);
                    $strand->fiber = $fiber;
                    $fiber->resume($strand);
                } else {
                    $this->launch($strand);
                }
            }
        } finally {
            self::$current = $previous;
        }

        if ($strand->done) {
            if (self::$idle) {
                self::$idle = false;
                $fiber = $strand->fiber;
                $strand->fiber = null;

                if ($fiber instanceof Fiber && count(self::$spare) < self::SPARE) {
                    self::$spare[] = $fiber;
                }
            } elseif ($strand->fiber instanceof Fiber) {
                unset($fiber);
                $this->detach($strand);
                $this->release($strand);
            }
        } elseif ($strand->state === Strand::RUNNING) {
            unset($fiber);
            $work = new ReflectionFunction($strand->work);
            $strand->error = new ForeignSuspension((string) $work->getFileName(), (int) $work->getStartLine());
            $this->release($strand);
            $strand->end();
        }
    }

    private function lead(Strand $strand): void
    {
        $budget = $this->budget;
        $timed = $this->measured && $this->logger instanceof LoggerInterface;
        $began = $timed ? hrtime(true) : 0;
        ++$this->leading;

        try {
            $this->step($strand);
        } finally {
            --$this->leading;
            $this->budget = $budget;
        }

        if ($timed && ($elapsed = hrtime(true) - $began) > $this->stall) {
            $this->pending[] = [$this->logger, LogLevel::WARNING, self::STALLED, self::stall($strand, $elapsed)];
        }
    }

    private function stalled(Strand $strand, int $elapsed): void
    {
        $this->log(LogLevel::WARNING, self::STALLED, self::stall($strand, $elapsed));
    }

    /** @return array{seconds: float, file: string, line: int} */
    private static function stall(Strand $strand, int $elapsed): array
    {
        $work = new ReflectionFunction($strand->work);

        return [
            'seconds' => (float) $elapsed / 1e9,
            'file' => (string) $work->getFileName(),
            'line' => (int) $work->getStartLine(),
        ];
    }

    private function report(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as [$logger, $level, $message, $context]) {
            try {
                $logger->log($level, $message, $context);
            } catch (Throwable) {
            }
        }
    }

    /** @param array<string, mixed> $context */
    private function log(string $level, string $message, array $context): void
    {
        try {
            $this->logger?->log($level, $message, $context);
        } catch (Throwable) {
        }
    }

    private static function admit(): void
    {
        self::$cap = self::$capacity ??= self::capacity();
        $fibers = self::$alive - count(self::$spare) + self::$unstarted;

        if ($fibers >= self::$cap) {
            throw new FiberLimit($fibers);
        }
    }

    private function launch(Strand $strand): void
    {
        $fiber = new Fiber(self::$worker ??= self::worker());
        $strand->fiber = $fiber;
        ++self::$alive;

        try {
            $fiber->start($strand);
        } catch (Exception $exception) {
            --self::$alive;
            $strand->fiber = null;
            $strand->error = str_starts_with($exception->getMessage(), 'Fiber stack allocate failed') ? new FiberLimit(self::$alive + self::$unstarted) : $exception;
            $strand->end();
        }
    }

    private static function capacity(): int
    {
        $raw = @file_get_contents(self::$mappings);
        $raw = is_string($raw) ? trim($raw) : '';

        if (preg_match('/^[0-9]{1,15}$/', $raw) !== 1 || (int) $raw < 1) {
            return PHP_INT_MAX;
        }

        return intdiv((int) $raw * 7, 16);
    }

    /** @internal */
    public static function probe(string $mappings = self::MAPPINGS, int $threshold = self::PROBE): void
    {
        self::$mappings = $mappings;
        self::$capacity = null;
        self::$cap = $threshold;
    }

    private static function worker(): Closure
    {
        return static function (Strand $strand): void {
            try {
                for (;;) {
                    $strand->run();
                    unset($strand);
                    self::$idle = true;

                    try {
                        /** @var Strand $strand */
                        $strand = Fiber::suspend();
                    } catch (FiberError) {
                        self::$idle = false;

                        return;
                    }
                }
            } finally {
                --self::$alive;
            }
        };
    }

    private function schedule(Strand $strand): void
    {
        $strand->queue?->remove($strand);

        if ($strand->slot >= 0) {
            if ($this->bounds instanceof Timers) {
                $this->disarm($strand);
            } else {
                $this->timers?->clear($strand);
            }
        }

        $stream = $strand->stream;

        if ($stream !== null) {
            $strand->stream = null;
            $this->driver?->unwatch($stream, $strand->writing, $strand);
        }

        $strand->state = Strand::READY;
        $this->ready[] = $strand;
    }

    private function disarm(Strand $strand): void
    {
        $bounds = $this->bounds;

        if ($bounds instanceof Timers && $bounds->holds($strand)) {
            $bounds->clear($strand);
        } else {
            $this->timers?->clear($strand);
        }
    }

    private function poll(?int $timeout): void
    {
        foreach ($this->driver()->wait($timeout) as $waiter) {
            if ($waiter instanceof Strand) {
                $waiter->stream = null;
                $this->wake($waiter, true);
            } elseif ($waiter instanceof Closure) {
                $waiter();
            }
        }
    }

    private function driver(): Driver
    {
        return $this->driver ??= Drivers::make($this->backend);
    }

    private function now(): int
    {
        if (!$this->virtual instanceof VirtualClock) {
            return hrtime(true);
        }

        return (self::microseconds($this->virtual->now()) - $this->origin) * 1_000;
    }

    private static function microseconds(DateTimeInterface $time): int
    {
        return $time->getTimestamp() * 1_000_000 + (int) $time->format('u');
    }
}
