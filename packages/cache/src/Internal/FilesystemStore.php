<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

use FilesystemIterator;
use Override;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use UnexpectedValueException;

/**
 * @internal
 */
final class FilesystemStore implements Store
{
    private readonly string $root;

    /** @var array<string, resource> */
    private array $locks = [];

    public function __construct(private readonly string $directory, private readonly string $namespace)
    {
        $this->root = $directory . '/' . hash('xxh128', $namespace);
    }

    #[Override]
    public function scope(): string
    {
        return 'fs:' . $this->directory . ':' . $this->namespace;
    }

    #[Override]
    public function fetch(array $keys): array
    {
        $found = [];
        set_error_handler(static fn(): bool => true);

        try {
            foreach ($keys as $key) {
                $path = $this->path($key);
                $bytes = str_contains($key, '@') ? self::readLocked($path) : file_get_contents($path);
                $value = is_string($bytes) ? FileFormat::decode($bytes) : null;

                if ($value !== null) {
                    $found[$key] = $value;
                }
            }
        } finally {
            restore_error_handler();
        }

        return $found;
    }

    #[Override]
    public function store(array $entries, float $now): bool
    {
        $stored = true;
        set_error_handler(static fn(): bool => true);

        try {
            foreach ($entries as $key => $entry) {
                $stored = self::write($this->path((string) $key), FileFormat::encode($entry), false) && $stored;
            }
        } finally {
            restore_error_handler();
        }

        return $stored;
    }

    #[Override]
    public function delete(array $keys): bool
    {
        $deleted = true;
        set_error_handler(static fn(): bool => true);

        try {
            foreach ($keys as $key) {
                $path = $this->path($key);
                $deleted = (unlink($path) || !is_file($path)) && $deleted;
            }
        } finally {
            restore_error_handler();
        }

        return $deleted;
    }

    #[Override]
    public function add(string $key, int $value): bool
    {
        set_error_handler(static fn(): bool => true);

        try {
            return self::write($this->path($key), FileFormat::counter($value), true);
        } finally {
            restore_error_handler();
        }
    }

    #[Override]
    public function increment(string $key): ?int
    {
        set_error_handler(static fn(): bool => true);

        try {
            $handle = fopen($this->path($key), 'r+');

            if ($handle === false) {
                return null;
            }

            flock($handle, LOCK_EX);
            $value = FileFormat::decode((string) stream_get_contents($handle));
            $next = is_int($value) ? $value + 1 : null;
            $written = $next !== null && rewind($handle) && fwrite($handle, FileFormat::counter($next)) === 13 && fflush($handle);
            fclose($handle);

            return $written ? $next : null;
        } finally {
            restore_error_handler();
        }
    }

    #[Override]
    public function lock(string $key): bool
    {
        $path = $this->path($key) . '.lock';
        set_error_handler(static fn(): bool => true);

        try {
            $handle = self::open($path, 'c');

            if ($handle === false) {
                return true;
            }

            if (flock($handle, LOCK_EX | LOCK_NB)) {
                $this->locks[$key] = $handle;

                return true;
            }

            fclose($handle);

            return false;
        } finally {
            restore_error_handler();
        }
    }

    #[Override]
    public function unlock(string $key): void
    {
        if (isset($this->locks[$key])) {
            flock($this->locks[$key], LOCK_UN);
            fclose($this->locks[$key]);
            unset($this->locks[$key]);
        }
    }

    #[Override]
    public function clear(): bool
    {
        if (!is_dir($this->root)) {
            return true;
        }

        $trash = $this->directory . '/.trash-' . bin2hex(random_bytes(8));
        set_error_handler(static fn(): bool => true);

        try {
            if (!rename($this->root, $trash)) {
                return !is_dir($this->root);
            }

            foreach (self::files($trash, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }

            rmdir($trash);

            return true;
        } catch (UnexpectedValueException) {
            return true;
        } finally {
            restore_error_handler();
        }
    }

    public function prune(float $now): int
    {
        if (!is_dir($this->root)) {
            return 0;
        }

        $removed = 0;
        set_error_handler(static fn(): bool => true);

        try {
            foreach (self::files($this->root, RecursiveIteratorIterator::LEAVES_ONLY) as $file) {
                $path = $file->getPathname();

                if (str_ends_with($path, '.lock')) {
                    self::pruneLock($path);

                    continue;
                }

                $expiry = FileFormat::expiry((string) file_get_contents($path, false, null, 0, 13));

                if ($expiry !== null && $expiry <= $now && unlink($path)) {
                    ++$removed;
                }
            }
        } catch (UnexpectedValueException) {
            return $removed;
        } finally {
            restore_error_handler();
        }

        return $removed;
    }

    private function path(string $key): string
    {
        $hash = hash('xxh128', $key);

        return $this->root . '/' . substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . '/' . $hash;
    }

    private static function readLocked(string $path): string|false
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            return false;
        }

        flock($handle, LOCK_SH);
        $bytes = stream_get_contents($handle);
        fclose($handle);

        return $bytes;
    }

    private static function write(string $path, string $bytes, bool $exclusive): bool
    {
        $temp = dirname($path) . '/.tmp-' . bin2hex(random_bytes(8));
        $handle = self::open($temp, 'x');

        if ($handle === false) {
            return false;
        }

        $written = chmod($temp, 0o600) && fwrite($handle, $bytes) === strlen($bytes);
        fclose($handle);
        $placed = $written && ($exclusive ? link($temp, $path) : rename($temp, $path));

        if ($exclusive || !$placed) {
            unlink($temp);
        }

        return $placed;
    }

    /**
     * @return resource|false
     */
    private static function open(string $path, string $mode)
    {
        $handle = fopen($path, $mode);

        if ($handle === false && (mkdir(dirname($path), 0o700, true) || is_dir(dirname($path)))) {
            $handle = fopen($path, $mode);
        }

        return $handle;
    }

    private static function pruneLock(string $path): void
    {
        if (is_file(substr($path, 0, -5))) {
            return;
        }

        $handle = fopen($path, 'r');

        if ($handle !== false && flock($handle, LOCK_EX | LOCK_NB)) {
            unlink($path);
        }

        if ($handle !== false) {
            fclose($handle);
        }
    }

    /**
     * @param RecursiveIteratorIterator::LEAVES_ONLY|RecursiveIteratorIterator::CHILD_FIRST $mode
     * @return iterable<SplFileInfo>
     */
    private static function files(string $directory, int $mode): iterable
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), $mode) as $file) {
            if ($file instanceof SplFileInfo) {
                yield $file;
            }
        }
    }
}
