<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

use PsrComponents\Cache\Exceptions\DirectoryNotWritable;
use PsrComponents\Cache\Exceptions\PosixUnavailable;
use PsrComponents\Cache\Exceptions\UnsafeDirectory;
use PsrComponents\Cache\Exceptions\UnsupportedPlatform;

/**
 * @internal
 */
final class Directory
{
    /**
     * @throws DirectoryNotWritable
     * @throws PosixUnavailable
     * @throws UnsafeDirectory
     * @throws UnsupportedPlatform
     */
    public static function prepare(?string $directory, bool $trustGroup, string $os = PHP_OS_FAMILY, ?int $uid = null, bool $posix = true): string
    {
        if ($os === 'Windows') {
            throw new UnsupportedPlatform($os);
        }

        $posix = $posix && extension_loaded('posix');

        if ($trustGroup && !$posix) {
            throw new PosixUnavailable();
        }

        $uid ??= self::uid($posix);
        $path = $directory ?? sys_get_temp_dir() . '/psr-components-cache-' . $uid;

        if (!self::create($path)) {
            throw new DirectoryNotWritable($path);
        }

        $real = $directory === null ? $path : realpath($path);
        $stat = is_string($real) ? ($directory === null ? lstat($real) : stat($real)) : false;

        if ($stat !== false && ($stat['mode'] & 0o170000) === 0o120000) {
            throw new UnsafeDirectory($path, 'is a symbolic link');
        }

        if (!is_string($real) || $stat === false || ($stat['mode'] & 0o170000) !== 0o040000) {
            throw new UnsafeDirectory($path, 'is not a directory');
        }

        if (($stat['mode'] & 0o002) !== 0) {
            throw new UnsafeDirectory($real, 'can be written by every user');
        }

        $ours = $trustGroup && $directory !== null && in_array($stat['gid'], [posix_getegid(), ...self::groups()], true);

        if ($stat['uid'] !== $uid && !$ours) {
            throw new UnsafeDirectory($real, 'belongs to another user');
        }

        if (($stat['mode'] & 0o020) !== 0 && !$ours) {
            throw new UnsafeDirectory($real, 'can be written by its group');
        }

        if (!is_writable($real)) {
            throw new DirectoryNotWritable($real);
        }

        return $real;
    }

    public static function uid(bool $posix = true): int
    {
        if ($posix && function_exists('posix_geteuid')) {
            return posix_geteuid();
        }

        $file = tempnam(sys_get_temp_dir(), 'psrc');
        $owner = is_string($file) ? fileowner($file) : false;
        if (is_string($file)) {
            unlink($file);
        }

        return is_int($owner) ? $owner : -1;
    }

    /**
     * @return list<int>
     */
    private static function groups(): array
    {
        $groups = posix_getgroups();

        return is_array($groups) ? $groups : [];
    }

    private static function create(string $path): bool
    {
        if (file_exists($path) || is_link($path)) {
            return true;
        }

        set_error_handler(static fn(): bool => true);

        try {
            return mkdir($path, 0o700, true) && chmod($path, 0o700) || is_dir($path);
        } finally {
            restore_error_handler();
        }
    }
}
