<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Tests\Fixtures;

use FilesystemIterator;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Cache\FilesystemPool;
use PsrComponents\Clock\SystemClock;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class Filesystems
{
    /** @var list<string> */
    private static array $created = [];

    public static function fresh(): string
    {
        $path = sys_get_temp_dir() . '/psrc-test-' . bin2hex(random_bytes(6));
        mkdir($path, 0o700);
        chmod($path, 0o700);

        if (self::$created === []) {
            register_shutdown_function(self::cleanup(...));
        }

        self::$created[] = $path;

        return (string) realpath($path);
    }

    public static function pool(?ClockInterface $clock = null, ?EventDispatcherInterface $dispatcher = null, ?int $defaultLifetime = null, string $namespace = '', ?string $directory = null): FilesystemPool
    {
        return new FilesystemPool(directory: $directory ?? self::fresh(), namespace: $namespace, defaultLifetime: $defaultLifetime, clock: $clock ?? new SystemClock(), dispatcher: $dispatcher);
    }

    public static function path(string $directory, string $namespace, string $key): string
    {
        $hash = hash('xxh128', $key);

        return $directory . '/' . hash('xxh128', $namespace) . '/' . substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . '/' . $hash;
    }

    public static function root(): bool
    {
        return function_exists('posix_geteuid') && posix_geteuid() === 0;
    }

    public static function cleanup(): void
    {
        foreach (self::$created as $path) {
            self::remove($path);
        }

        self::$created = [];
    }

    public static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        chmod($path, 0o700);

        /** @var iterable<SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($files as $file) {
            if ($file->isDir() && !$file->isLink()) {
                chmod($file->getPathname(), 0o700);
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }

        rmdir($path);
    }
}
