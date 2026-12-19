<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Tests\Fixtures;

use FilesystemIterator;
use PHPUnit\Framework\SkippedWithMessageException;
use Psr\Clock\ClockInterface;
use PsrComponents\Cache\ApcuPool;
use PsrComponents\Cache\Exceptions\ApcuUnavailable;
use PsrComponents\Cache\FilesystemPool;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class Pools
{
    /** @var list<string> */
    private static array $created = [];

    public static function filesystem(ClockInterface $clock): FilesystemPool
    {
        $path = sys_get_temp_dir() . '/psrc-simple-' . bin2hex(random_bytes(6));
        mkdir($path, 0o700);
        chmod($path, 0o700);

        if (self::$created === []) {
            register_shutdown_function(self::cleanup(...));
        }

        self::$created[] = $path;

        return new FilesystemPool(directory: (string) realpath($path), clock: $clock);
    }

    public static function apcu(ClockInterface $clock): ApcuPool
    {
        try {
            $pool = new ApcuPool(namespace: 'simple-cache', clock: $clock);
        } catch (ApcuUnavailable $unavailable) {
            throw new SkippedWithMessageException($unavailable->getMessage());
        }

        $pool->clear();

        return $pool;
    }

    public static function cleanup(): void
    {
        foreach (self::$created as $path) {
            /** @var iterable<SplFileInfo> $files */
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

            foreach ($files as $file) {
                $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }

            rmdir($path);
        }

        self::$created = [];
    }
}
