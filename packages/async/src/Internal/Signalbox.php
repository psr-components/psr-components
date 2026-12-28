<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Closure;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Signals;
use ValueError;
use WeakReference;

/** @internal */
final class Signalbox
{
    public const int PATIENCE = 100_000_000;

    private const int STANDARD = 31;

    public static int $open = 0;

    /** @var array<int, array<int, WeakReference<Signals>>> */
    private static array $holders = [];

    /** @var array<int, (callable(): mixed)|int> */
    private static array $previous = [];

    /** @var array<int, true> */
    private static array $arrived = [];

    /** @var (Closure(int): void)|null */
    private static ?Closure $recorder = null;

    public static function hold(Signals $holder, int $signal): void
    {
        if (!isset(self::$holders[$signal])) {
            self::install($signal);
        }

        self::$holders[$signal][spl_object_id($holder)] = WeakReference::create($holder);
        ++self::$open;
    }

    public static function release(Signals $holder, int $signal): void
    {
        unset(self::$holders[$signal][spl_object_id($holder)]);
        --self::$open;

        if (self::$holders[$signal] !== []) {
            return;
        }

        pcntl_signal($signal, self::$previous[$signal]);
        unset(self::$holders[$signal], self::$previous[$signal], self::$arrived[$signal]);
    }

    public static function dispatch(): void
    {
        pcntl_signal_dispatch();

        if (self::$arrived === []) {
            return;
        }

        $arrived = self::$arrived;
        self::$arrived = [];

        foreach ($arrived as $signal => $_) {
            foreach (self::$holders[$signal] ?? [] as $holder) {
                $holder->get()?->deliver($signal);
            }
        }
    }

    private static function install(int $signal): void
    {
        try {
            /** @psalm-var (callable(): mixed)|int $previous */
            $previous = pcntl_signal_get_handler($signal);
        } catch (ValueError) {
            throw new InvalidOption('signals', sprintf('cannot hold %d, which is not a signal this system has; pass a signal such as SIGINT, SIGTERM or SIGHUP', $signal));
        }

        if ($signal === SIGKILL || $signal === SIGSTOP || ($signal > self::STANDARD && defined('SIGRTMIN') && $signal < SIGRTMIN)) {
            throw new InvalidOption('signals', sprintf('cannot hold %d, which no process may catch; pass a signal such as SIGINT, SIGTERM or SIGHUP', $signal));
        }

        pcntl_signal($signal, self::$recorder ??= static function (int $signal): void {
            self::$arrived[$signal] = true;
        });
        self::$previous[$signal] = $previous;
    }
}
