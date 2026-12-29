<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use PsrComponents\Async\Net\Certificate;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Net\TlsServer;
use Throwable;

final class Traces
{
    private const int DEPTH = 6;

    public static function kept(Closure $call): mixed
    {
        $ignored = (string) ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            return $call();
        } finally {
            ini_set('zend.exception_ignore_args', $ignored);
        }
    }

    public static function arguments(?Throwable $thrown): int
    {
        $count = 0;

        for ($link = $thrown; $link instanceof Throwable; $link = $link->getPrevious()) {
            foreach ($link->getTrace() as $frame) {
                $count += \count($frame['args'] ?? []);
            }
        }

        return $count;
    }

    /** @return list<string> */
    public static function showing(?Throwable $thrown, string $needle): array
    {
        $found = [];

        for ($link = $thrown; $link instanceof Throwable; $link = $link->getPrevious()) {
            foreach ($link->getTrace() as $index => $frame) {
                foreach ($frame['args'] ?? [] as $position => $argument) {
                    if (self::holds($argument, $needle, self::DEPTH)) {
                        $found[] = sprintf('%s #%d %s%s%s() argument %d', $link::class, $index, $frame['class'] ?? '', $frame['type'] ?? '', $frame['function'], $position);
                    }
                }
            }
        }

        return $found;
    }

    private static function holds(mixed $value, string $needle, int $depth): bool
    {
        if (is_string($value)) {
            return str_contains($value, $needle);
        }

        if ($value instanceof Certificate || $value instanceof TlsServer || $value instanceof TlsClient) {
            ob_start();
            var_dump($value);

            return str_contains(ob_get_clean() . print_r($value, true) . var_export($value, true), $needle);
        }

        if (!is_array($value) || $depth === 0) {
            return false;
        }

        return array_any($value, static fn(mixed $inner, int|string $key): bool => self::holds($key, $needle, 0) || self::holds($inner, $needle, $depth - 1));
    }
}
