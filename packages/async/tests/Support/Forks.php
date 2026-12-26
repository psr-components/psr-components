<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use RuntimeException;
use Throwable;

final class Forks
{
    public const int SECONDS = 5;

    /** @param resource $report */
    public static function tell(mixed $report, Throwable $failure): void
    {
        fwrite($report, 'the child threw ' . $failure::class . ': ' . $failure->getMessage());
    }

    /** @param resource $reported */
    public static function hear(mixed $reported): string
    {
        $read = [$reported];
        $write = $except = null;

        if ((int) stream_select($read, $write, $except, self::SECONDS) === 0) {
            return 'no report from the child within ' . self::SECONDS . ' seconds';
        }

        return (string) fread($reported, 1_024);
    }

    public static function reap(int $pid): int
    {
        $deadline = hrtime(true) + self::SECONDS * 1_000_000_000;
        $status = 0;

        while (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
            if (hrtime(true) > $deadline) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);

                throw new RuntimeException('The forked child ' . $pid . ' did not end within ' . self::SECONDS . ' seconds, so the test killed it.');
            }

            usleep(1_000);
        }

        return $status;
    }
}
