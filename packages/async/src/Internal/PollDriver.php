<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\FailedHandleAddException;
use Io\Poll\FailedPollWaitException;
use Io\Poll\InvalidHandleException;
use Io\Poll\Watcher;
use Override;
use PsrComponents\Async\Exceptions\InvalidOption;
use StreamPollHandle;
use Time\Duration;
use WeakMap;

/** @internal */
final class PollDriver implements Driver
{
    private const int LONGEST = 86_400_000_000_000;

    private const int BOUND = 1_000_000_000;

    private const array STREAMS = ['resource (stream)' => true, 'resource (persistent stream)' => true];

    private const array UNPOLLABLE = [0o100000 => true, 0o020000 => true, 0o060000 => true];

    private const array FILES = ['STDIO' => true, 'TEMP' => true];

    /** @var ?WeakMap<self, true> */
    private static ?WeakMap $live = null;

    private ?Context $context = null;

    private ?Context $asking = null;

    private int $process = 0;

    private readonly Duration $zero;

    private readonly Duration $bound;

    private readonly bool $foresees;

    /** @var array{1: list<Event>, 2: list<Event>, 3: list<Event>} */
    private readonly array $interests;

    /** @var array<int, resource|closed-resource> */
    private array $streams = [];

    /** @var array<int, Watcher> */
    private array $watchers = [];

    /** @var array<int, int<1, 3>> */
    private array $masks = [];

    /** @var array<int, true> */
    private array $lingering = [];

    /** @var array<int, true> */
    private array $unpolled = [];

    /** @var array<int, array<int, object>> */
    private array $waiters = [];

    private int $armed = 0;

    private int $watching = 0;

    private ?Operations $operations = null;

    public function __construct(string $family = PHP_OS_FAMILY)
    {
        $this->zero = Duration::fromNanoseconds(0);
        $this->bound = Duration::fromNanoseconds(self::BOUND);
        $this->foresees = $family !== 'Linux';
        $this->interests = [1 => [Event::Read], 2 => [Event::Write], 3 => [Event::Read, Event::Write]];
    }

    #[Override]
    public function watch(mixed $stream, bool $write, object $waiter, bool $blocked = false): void
    {
        if (!is_resource($stream) || (!isset($this->streams[(int) $stream]) && !isset(self::STREAMS[get_debug_type($stream)]))) {
            throw new InvalidOption('stream', sprintf('must be an open stream resource, not %s; pass a socket, a pipe or a file that is still open, such as one from stream_socket_client() or fopen()', get_debug_type($stream)));
        }

        $id = (int) $stream;
        $bit = $write ? 2 : 1;

        if ((($this->masks[$id] ?? 0) & $bit) === 0 && !isset($this->unpolled[$id])) {
            $this->widen($stream, $id, $bit);
        }

        if (!$write && !$blocked && !isset($this->unpolled[$id])) {
            self::fill($stream);
        }

        $this->waiters[$write ? -$id : $id][++$this->armed] = $waiter;
        ++$this->watching;
    }

    #[Override]
    public function unwatch(mixed $stream, bool $write, object $waiter): void
    {
        $id = (int) $stream;
        $key = $write ? -$id : $id;
        $armed = array_search($waiter, $this->waiters[$key] ?? [], true);

        if ($armed === false) {
            return;
        }

        unset($this->waiters[$key][$armed]);
        --$this->watching;

        if ($this->waiters[$key] !== []) {
            return;
        }

        unset($this->waiters[$key]);
        $this->lingering[$id] = true;
    }

    #[Override]
    public function watching(): int
    {
        if ($this->lingering !== []) {
            $this->settle();
        }

        return $this->watching;
    }

    #[Override]
    public function readable(mixed $stream): bool
    {
        return SelectDriver::readableNow($stream) ?? $this->ask($stream);
    }

    #[Override]
    public function flagged(mixed $stream): ?bool
    {
        return $this->foresees ? null : ($this->watchers[(int) $stream] ?? null)?->hasTriggered(Event::Error);
    }

    #[Override]
    public function operations(): Operations
    {
        return $this->operations ??= new StreamOperations();
    }

    #[Override]
    public function wait(?int $nanoseconds): array
    {
        if ($this->lingering !== []) {
            $this->settle();
        }

        if ($this->streams === []) {
            self::idle($nanoseconds);

            return [];
        }

        $context = $this->context();

        if ($this->unpolled !== [] || $nanoseconds === 0) {
            $timeout = $this->zero;
        } elseif ($nanoseconds === null) {
            $timeout = $this->bound;
        } else {
            $timeout = Duration::fromNanoseconds($nanoseconds < self::LONGEST ? $nanoseconds : self::LONGEST);
        }

        try {
            $watchers = $context->wait($timeout);
        } catch (FailedPollWaitException $failure) {
            if ($failure->getCode() !== FailedPollWaitException::ERROR_INTERRUPTED) {
                throw $failure;
            }

            return [];
        }

        $waiters = [];

        foreach ($watchers as $watcher) {
            /** @var int $id */
            $id = $watcher->getData();

            if (isset($this->waiters[$id], $this->waiters[-$id])) {
                $write = $watcher->hasTriggered(Event::Write);
                $read = !$write || $watcher->hasTriggered(Event::Read);
            } else {
                $read = isset($this->waiters[$id]);
                $write = !$read;
            }

            if ($read) {
                $waiters += $this->waiters[$id];
                unset($this->waiters[$id]);
            }

            if ($write) {
                $waiters += $this->waiters[-$id] ?? [];
                unset($this->waiters[-$id]);
            }

            $this->lingering[$id] = true;
        }

        foreach ($this->unpolled as $id => $_) {
            if (is_resource($this->streams[$id])) {
                $waiters += ($this->waiters[$id] ?? []) + ($this->waiters[-$id] ?? []);
            } else {
                $this->watching -= count($this->waiters[$id] ?? []) + count($this->waiters[-$id] ?? []);
            }

            unset($this->waiters[$id], $this->waiters[-$id], $this->streams[$id], $this->unpolled[$id]);
        }

        if ($waiters === []) {
            if ($timeout === $this->bound) {
                $this->forget();
            }

            return [];
        }

        $this->watching -= count($waiters);
        ksort($waiters);

        return array_values($waiters);
    }

    public static function shed(): void
    {
        if (!self::$live instanceof WeakMap) {
            return;
        }

        $process = (int) getmypid();

        foreach (self::$live as $driver => $_) {
            if ($driver->context instanceof Context && $driver->process !== $process) {
                $driver->asking = null;
                $driver->context = null;
                $driver->watchers = [];
            }
        }
    }

    private function context(): Context
    {
        $process = (int) getmypid();

        if ($this->context instanceof Context && $this->process === $process) {
            return $this->context;
        }

        self::shed();

        if (!$this->context instanceof Context) {
            if (!self::$live instanceof WeakMap) {
                self::$live = new WeakMap();
                register_shutdown_function(self::release(...));
            }

            self::$live[$this] = true;
        }

        $inherited = array_keys($this->masks);
        $this->context = null;
        $this->watchers = [];
        $context = new Context();
        $this->context = $context;
        $this->process = $process;

        foreach ($inherited as $id) {
            $events = $this->events($id);
            unset($this->masks[$id], $this->lingering[$id]);

            if ($events === 0) {
                unset($this->streams[$id]);
            } elseif (is_resource($this->streams[$id])) {
                $this->watchers[$id] = $context->add(new StreamPollHandle($this->streams[$id]), $this->interests[$events], $id);
                $this->masks[$id] = $events;
            }
        }

        return $context;
    }

    /** @param resource $stream */
    private function ask(mixed $stream): bool
    {
        $this->context();
        $asking = $this->asking ??= new Context();
        $watcher = $asking->add(new StreamPollHandle($stream), $this->interests[1]);

        try {
            return $asking->wait($this->zero) !== [];
        } finally {
            $watcher->remove();
        }
    }

    /**
     * @param resource $stream
     * @param int<1, 2> $bit
     */
    private function widen(mixed $stream, int $id, int $bit): void
    {
        $context = $this->context();
        $watcher = $this->watchers[$id] ?? null;

        if (!$watcher instanceof Watcher) {
            $this->add($context, $stream, $id, $bit);

            return;
        }

        $watcher->modifyEvents($this->interests[3]);
        $this->masks[$id] = 3;
    }

    private function settle(): void
    {
        $checked = false;

        foreach ($this->lingering as $id => $_) {
            $events = $this->events($id);

            if ($events === ($this->masks[$id] ?? $events)) {
                if ($events === 0) {
                    unset($this->streams[$id], $this->unpolled[$id]);
                }

                continue;
            }

            if (!$checked) {
                $checked = true;
                $this->context();
            }

            $this->arm($id, $events);
        }

        $this->lingering = [];
    }

    /**
     * @param resource $stream
     * @param int<1, 3> $events
     */
    private function add(Context $context, mixed $stream, int $id, int $events): void
    {
        if ($this->foresees && self::regular($stream)) {
            $this->unpolled[$id] = true;
            $this->streams[$id] = $stream;

            return;
        }

        try {
            $this->watchers[$id] = @$context->add(new StreamPollHandle($stream), $this->interests[$events], $id);
            $this->masks[$id] = $events;
        } catch (InvalidHandleException) {
            throw new InvalidOption('stream', 'cannot be watched for readiness, since it has no descriptor the operating system can poll; pass a socket, a pipe or a file');
        } catch (FailedHandleAddException $failure) {
            if (!self::unpollable($stream)) {
                throw $failure;
            }

            $this->unpolled[$id] = true;
        }

        $this->streams[$id] = $stream;
    }

    /** @param int<0, 3> $events */
    private function arm(int $id, int $events): void
    {
        $watcher = $this->watchers[$id] ?? null;

        if ($watcher instanceof Watcher && $watcher->isActive()) {
            if ($events === 0) {
                $watcher->remove();
            } else {
                $watcher->modifyEvents($this->interests[$events]);
            }
        }

        if ($events === 0) {
            unset($this->streams[$id], $this->watchers[$id], $this->masks[$id], $this->unpolled[$id]);
        } else {
            $this->masks[$id] = $events;
        }
    }

    /** @return int<0, 3> */
    private function events(int $id): int
    {
        return (isset($this->waiters[$id]) ? 1 : 0) | (isset($this->waiters[-$id]) ? 2 : 0);
    }

    private function forget(): void
    {
        foreach ($this->streams as $id => $stream) {
            if (!is_resource($stream)) {
                $this->watching -= count($this->waiters[$id] ?? []) + count($this->waiters[-$id] ?? []);
                unset($this->waiters[$id], $this->waiters[-$id], $this->streams[$id], $this->watchers[$id], $this->masks[$id]);
            }
        }
    }

    private static function release(): void
    {
        $process = (int) getmypid();

        foreach (self::$live ?? [] as $driver => $_) {
            if ($driver->process !== $process) {
                $driver->asking = null;
                $driver->context = null;
                $driver->watchers = [];
                $driver->masks = [];
                $driver->lingering = [];
            }
        }
    }

    /** @param resource $stream */
    private static function regular(mixed $stream): bool
    {
        return isset(self::FILES[stream_get_meta_data($stream)['stream_type']]) && ((fstat($stream)['mode'] ?? 0) & 0o170000) === 0o100000;
    }

    /** @param resource $stream */
    private static function unpollable(mixed $stream): bool
    {
        $stat = fstat($stream);

        return $stat !== false && isset(self::UNPOLLABLE[$stat['mode'] & 0o170000]);
    }

    /** @param resource $stream */
    private static function fill(mixed $stream): void
    {
        $meta = stream_get_meta_data($stream);

        if (!isset($meta['crypto']) || $meta['unread_bytes'] > 0) {
            return;
        }

        $read = [$stream];
        $write = null;
        $except = null;
        @stream_select($read, $write, $except, 0);
    }

    private static function idle(?int $nanoseconds): void
    {
        if ($nanoseconds !== null && $nanoseconds > 0) {
            time_nanosleep(intdiv($nanoseconds, 1_000_000_000), $nanoseconds % 1_000_000_000);
        }
    }
}
