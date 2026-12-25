<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Override;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\InvalidOption;
use TypeError;
use ValueError;

/** @internal */
final class SelectDriver implements Driver
{
    private const int LIMIT = 1_024;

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

    #[Override]
    public function watch(mixed $stream, bool $write, object $waiter): void
    {
        if (!isset(self::STREAMS[get_debug_type($stream)])) {
            throw new InvalidOption('stream', 'must be an open stream resource');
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
    public function wait(?int $nanoseconds): array
    {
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
            $this->read = array_filter($this->read, is_resource(...));
            $this->write = array_filter($this->write, is_resource(...));

            return $this->wait(0);
        } catch (ValueError) {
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

        try {
            if (@stream_select($read, $write, $except, -1) === false) {
                throw new DescriptorLimit(self::LIMIT);
            }
        } catch (ValueError) {
        }

        if (count($this->checked) === self::LIMIT) {
            $this->checked = [];
        }

        $this->checked[$id] = true;
    }

    private static function idle(?int $nanoseconds): void
    {
        if ($nanoseconds !== null && $nanoseconds > 0) {
            time_nanosleep(intdiv($nanoseconds, 1_000_000_000), $nanoseconds % 1_000_000_000);
        }
    }
}
