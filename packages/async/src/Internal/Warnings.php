<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Closure;

/** @internal */
final class Warnings
{
    /** @var list<string> */
    private static array $caught = [];

    /** @var list<list<string>> */
    private static array $outer = [];

    private static int $depth = 0;

    /** @var (Closure(int, string): bool)|null */
    private static ?Closure $handler = null;


    public static function exhausted(string $message): bool
    {
        return preg_match('/open files|file descriptors|buffer space|memory/', $message) === 1;
    }

    public static function handshakeFailure(string $message): bool
    {
        return preg_match('/error:(?:0A000410|14[0-9A-F]{3}410):/', $message) === 1;
    }

    public static function full(string $message): bool
    {
        return preg_match('/temporarily unavailable|buffer space/', $message) === 1;
    }

    public static function tooLong(string $message): bool
    {
        return str_contains($message, 'too long');
    }

    /** @return array{mixed, list<string>} */
    public static function collect(Closure $call): array
    {
        self::start();

        try {
            return [$call(), self::$caught];
        } finally {
            self::stop();
        }
    }

    public static function start(): void
    {
        if (self::$depth++ > 0) {
            self::$outer[] = self::$caught;
            self::$caught = [];
        }

        set_error_handler(self::$handler ??= static function (int $level, string $message): bool {
            self::$caught[] = $message;

            return true;
        });
    }

    /** @return list<string> */
    public static function stop(): array
    {
        restore_error_handler();
        $caught = self::$caught;
        self::$caught = --self::$depth > 0 ? array_pop(self::$outer) ?? [] : [];

        return $caught;
    }
}
