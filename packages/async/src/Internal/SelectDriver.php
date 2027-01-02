<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Closure;
use Override;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\InvalidOption;
use TypeError;
use ValueError;

/** @internal */
final class SelectDriver implements Driver
{
    private const int LIMIT = 1_024;

    private const int LONGEST = 86_400_000_000_000;

    private const array STREAMS = ['resource (stream)' => true, 'resource (persistent stream)' => true];

    /** @var array<int, resource> */
    private array $read = [];

    /** @var array<int, resource> */
    private array $write = [];

    /** @var array<int, array<int, object>> */
    private array $waiters = [];

    /** @var array<int, true> */
    private array $checked = [];

    private int $armed = 0;

    private int $watching = 0;

    private ?Operations $operations = null;

    /** @var (Closure(): bool)|null */
    private static ?Closure $quiet = null;

    #[Override]
    public function watch(mixed $stream, bool $write, object $waiter, bool $blocked = false): void
    {
        if (!is_resource($stream) || (!isset($this->checked[(int) $stream]) && !isset(self::STREAMS[get_debug_type($stream)]))) {
            throw new InvalidOption('stream', sprintf('must be an open stream resource, not %s; pass a socket, a pipe or a file that is still open, such as one from stream_socket_client() or fopen()', get_debug_type($stream)));
        }

        $id = (int) $stream;

        if (!isset($this->checked[$id])) {
            $this->check($stream, $id);
        }

        if ($write) {
            $this->write[$id] = $stream;
            $this->waiters[-$id][++$this->armed] = $waiter;
        } else {
            $this->read[$id] = $stream;
            $this->waiters[$id][++$this->armed] = $waiter;
        }

        ++$this->watching;
    }

    #[Override]
    public function unwatch(mixed $stream, bool $write, object $waiter): void
    {
        $key = $write ? -(int) $stream : (int) $stream;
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

        if ($write) {
            unset($this->write[-$key]);
        } else {
            unset($this->read[$key]);
        }
    }

    #[Override]
    public function watching(): int
    {
        return $this->watching;
    }

    #[Override]
    public function readable(mixed $stream): ?bool
    {
        return self::readableNow($stream);
    }

    #[Override]
    public function flagged(mixed $stream): ?bool
    {
        return null;
    }

    /** @param resource $stream */
    public static function readableNow(mixed $stream): ?bool
    {
        $read = [$stream];
        $write = null;
        $except = null;
        set_error_handler(self::$quiet ??= static fn(): bool => true);

        try {
            $ready = stream_select($read, $write, $except, 0);
        } finally {
            restore_error_handler();
        }

        return $ready === false ? null : $ready > 0;
    }

    #[Override]
    public function operations(): Operations
    {
        return $this->operations ??= new StreamOperations();
    }

    #[Override]
    public function wait(?int $nanoseconds): array
    {
        if ($nanoseconds > self::LONGEST) {
            $nanoseconds = self::LONGEST;
        }

        if ($this->read === [] && $this->write === []) {
            self::idle($nanoseconds);

            return [];
        }

        $read = $this->read;
        $write = $this->write;
        $except = null;

        try {
            $ready = @stream_select($read, $write, $except, $nanoseconds === null ? null : intdiv($nanoseconds, 1_000_000_000), $nanoseconds === null ? null : intdiv($nanoseconds % 1_000_000_000 + 999, 1_000));
        } catch (TypeError) {
            $this->forget();

            return $this->wait(0);
        } catch (ValueError) {
            $this->forget();
            self::idle($nanoseconds);

            return [];
        }

        if ($ready === false || $ready === 0) {
            return [];
        }

        $waiters = [];

        /** @var array<int, resource> $read */
        foreach ($read as $id => $_) {
            $waiters += $this->waiters[$id];
            unset($this->waiters[$id], $this->read[$id]);
        }

        /** @var array<int, resource> $write */
        foreach ($write as $id => $_) {
            $waiters += $this->waiters[-$id];
            unset($this->waiters[-$id], $this->write[$id]);
        }

        $this->watching -= count($waiters);

        if ($ready > 1) {
            ksort($waiters);
        }

        return array_values($waiters);
    }

    /** @param resource $stream */
    private function check(mixed $stream, int $id): void
    {
        $read = [$stream];
        $write = null;
        $except = null;
        $warned = false;
        set_error_handler(static function () use (&$warned): bool {
            $warned = true;

            return true;
        });

        try {
            $ready = stream_select($read, $write, $except, 0);
        } catch (ValueError) {
            $ready = null;
        } finally {
            restore_error_handler();
        }

        if ($ready === false) {
            throw new DescriptorLimit(self::LIMIT);
        }

        if ($warned) {
            throw new InvalidOption('stream', 'cannot be watched for readiness, since it has no descriptor the operating system can poll; pass a socket, a pipe or a file');
        }

        if (count($this->checked) === self::LIMIT) {
            $this->checked = [];
        }

        $this->checked[$id] = true;
    }

    private function forget(): void
    {
        $closed = static fn(mixed $stream): bool => !is_resource($stream);

        foreach (array_filter($this->read, $closed) as $id => $_) {
            $this->watching -= count($this->waiters[$id]);
            unset($this->waiters[$id], $this->read[$id]);
        }

        foreach (array_filter($this->write, $closed) as $id => $_) {
            $this->watching -= count($this->waiters[-$id]);
            unset($this->waiters[-$id], $this->write[$id]);
        }
    }

    private static function idle(?int $nanoseconds): void
    {
        if ($nanoseconds !== null && $nanoseconds > 0) {
            time_nanosleep(intdiv($nanoseconds, 1_000_000_000), $nanoseconds % 1_000_000_000);
        }
    }
}
