<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use Closure;

final class Descriptors
{
    public static function high(Closure $body): mixed
    {
        $limit = self::open() + 1_200;

        if (!function_exists('posix_setrlimit')) {
            test()->markTestSkipped(sprintf('cannot raise the descriptor limit to %d', $limit));
        }

        $limits = posix_getrlimit();
        $soft = is_int($limits['soft openfiles']) ? $limits['soft openfiles'] : PHP_INT_MAX;
        $hard = is_int($limits['hard openfiles']) ? $limits['hard openfiles'] : PHP_INT_MAX;

        if ($hard < $limit || !posix_setrlimit(POSIX_RLIMIT_NOFILE, $limit, $hard)) {
            test()->markTestSkipped(sprintf('cannot raise the descriptor limit to %d', $limit));
        }

        $files = [];

        try {
            for ($i = 0; $i < 1_030; ++$i) {
                $files[] = fopen(__FILE__, 'r');
            }

            return $body();
        } finally {
            foreach ($files as $file) {
                if (is_resource($file)) {
                    fclose($file);
                }
            }

            posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
        }
    }

    private static function open(): int
    {
        $entries = scandir('/dev/fd');

        return $entries === false ? 0 : count($entries);
    }
}
