<?php

declare(strict_types=1);

namespace Io\Poll;

use StreamPollHandle;
use Time\Duration;
use ValueError;

final class Context
{
    private const int UNSUPPORTED = 11;

    private const int INTERRUPTED = 7;

    private const int SYSTEM = 1;

    public static int $maxUserWatches = PHP_INT_MAX;

    public static ?int $waitFailure = null;

    public static bool $kqueue = false;

    /** @var array<int, Watcher> */
    private array $watchers = [];

    /** @param list<Event> $events */
    public function add(StreamPollHandle $handle, array $events, mixed $data = null): Watcher
    {
        $stream = $handle->stream;
        $meta = stream_get_meta_data($stream);

        if (!isset($meta['crypto']) && !self::pollable($stream)) {
            trigger_error('Io\\Poll\\Context::add(): Cannot represent the stream as a pollable descriptor', E_USER_WARNING);

            throw new InvalidHandleException('Invalid handle for polling');
        }

        $type = $meta['stream_type'];
        $mode = (fstat($stream)['mode'] ?? 0) & 0o170000;

        if (!(self::$kqueue && self::file($stream)) && ($type === 'TEMP' || ($type === 'STDIO' && in_array($mode, [0o100000, 0o020000, 0o060000], true) && !stream_isatty($stream)))) {
            throw new FailedHandleAddException('Failed to add handle', self::UNSUPPORTED);
        }

        if (count($this->watchers) >= self::$maxUserWatches) {
            throw new FailedHandleAddException('Failed to add handle', self::SYSTEM);
        }

        $watcher = new Watcher($handle, $events, $data, $this);
        $this->watchers[spl_object_id($watcher)] = $watcher;

        return $watcher;
    }

    /** @param resource $stream */
    private static function file(mixed $stream): bool
    {
        $type = stream_get_meta_data($stream)['stream_type'];

        return $type === 'TEMP' || ($type === 'STDIO' && ((fstat($stream)['mode'] ?? 0) & 0o170000) === 0o100000);
    }

    /** @param resource $stream */
    private static function ended(mixed $stream): bool
    {
        return self::file($stream) && ftell($stream) >= (fstat($stream)['size'] ?? 0);
    }

    /** @param resource $stream */
    private static function pollable(mixed $stream): bool
    {
        $read = [$stream];
        $write = null;
        $except = null;
        $pollable = true;
        set_error_handler(static function () use (&$pollable): bool {
            $pollable = false;

            return true;
        });

        try {
            stream_select($read, $write, $except, -1);
        } catch (ValueError) {
        } finally {
            restore_error_handler();
        }

        return $pollable;
    }

    public function retire(Watcher $watcher): void
    {
        unset($this->watchers[spl_object_id($watcher)]);
    }

    /** @return list<Watcher> */
    public function wait(?Duration $timeout = null, ?int $maxEvents = null): array
    {
        if (self::$waitFailure !== null) {
            throw new FailedPollWaitException('Poll wait failed', self::$waitFailure);
        }

        $read = [];
        $write = [];
        $sealed = [];

        foreach ($this->watchers as $key => $watcher) {
            if (!$watcher->isActive()) {
                unset($this->watchers[$key]);

                continue;
            }

            $stream = $watcher->handle->stream;

            if (in_array(Event::Read, $watcher->events, true) && !(self::$kqueue && self::ended($stream))) {
                $read[$key] = $stream;
                $meta = stream_get_meta_data($stream);

                if (isset($meta['crypto']) && $meta['unread_bytes'] === 0) {
                    $sealed[$key] = true;
                }
            }

            if (in_array(Event::Write, $watcher->events, true)) {
                $write[$key] = $stream;
            }
        }

        if ($read === [] && $write === []) {
            if ($timeout instanceof Duration) {
                time_nanosleep($timeout->seconds, $timeout->nanoseconds);
            }

            return [];
        }

        $except = null;
        $ready = @stream_select($read, $write, $except, $timeout?->seconds, $timeout === null ? null : intdiv($timeout->nanoseconds + 999, 1_000));

        if ($ready === false) {
            throw new FailedPollWaitException('Poll wait failed', self::INTERRUPTED);
        }

        $triggered = [];

        foreach ($read as $key => $stream) {
            if (!isset($sealed[$key]) || stream_get_meta_data($stream)['unread_bytes'] === 0) {
                $triggered[$key][] = Event::Read;
            }
        }

        foreach ($write as $key => $_) {
            $triggered[$key][] = Event::Write;
        }

        $watchers = [];

        foreach ($triggered as $key => $events) {
            $watcher = $this->watchers[$key];
            $watcher->triggered = $events;
            $watchers[] = $watcher;
        }

        return $watchers;
    }
}
