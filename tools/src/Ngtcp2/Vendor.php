<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Ngtcp2;

use FilesystemIterator;
use Generator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final readonly class Vendor
{
    private const array REQUIRED = ['lib/includes/ngtcp2', 'crypto/includes', 'crypto/shared.c', 'crypto/shared.h', 'crypto/ossl/ossl.c', 'COPYING'];

    private const string VERSION_HEADER = 'lib/includes/ngtcp2/version.h';

    public static function install(string $source, string $target, string $version, string $sha256): void
    {
        if (preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $version, $parts) !== 1) {
            throw new InvalidArgumentException(\sprintf('The version "%s" is not major.minor.patch. Pass a release such as 1.27.0.', $version));
        }

        if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
            throw new InvalidArgumentException('The SHA-256 must be 64 lowercase hexadecimal characters. Pass the hash of the release tarball.');
        }

        foreach (self::REQUIRED as $path) {
            if (!file_exists($source . '/' . $path)) {
                throw new RuntimeException(\sprintf('The release tree %s has no %s. Pass the extracted ngtcp2 release directory.', $source, $path));
            }
        }

        $template = $source . '/' . self::VERSION_HEADER . '.in';

        if (!is_file($source . '/' . self::VERSION_HEADER) && !is_file($template)) {
            throw new RuntimeException(\sprintf('The release tree %s has no %s or %s.in. Pass the extracted ngtcp2 release directory.', $source, self::VERSION_HEADER, self::VERSION_HEADER));
        }

        $staging = $target . '.new';
        $previous = $target . '.old';
        self::remove($staging);
        self::remove($previous);

        $files = [];

        foreach (self::files($source) as $path) {
            if (self::wanted($path)) {
                $files[$path] = true;
            }
        }

        foreach (array_keys($files) as $path) {
            self::write($staging . '/' . $path, (string) file_get_contents($source . '/' . $path));
        }

        if (!isset($files[self::VERSION_HEADER])) {
            self::write($staging . '/' . self::VERSION_HEADER, strtr((string) file_get_contents($template), [
                '@PACKAGE_VERSION@' => $version,
                '@PACKAGE_VERSION_NUM@' => \sprintf('0x%02x%02x%02x', $parts[1], $parts[2], $parts[3]),
            ]));
        }

        $sources = [];

        foreach (self::files($staging) as $path) {
            if (str_ends_with($path, '.c')) {
                $sources[] = 'vendor/ngtcp2/' . $path;
            }
        }

        sort($sources);
        self::write($staging . '/VERSION', $version . "\nsha256:" . $sha256 . "\n");
        self::write($staging . '/SOURCES', implode("\n", $sources) . "\n");

        if (is_dir($target)) {
            rename($target, $previous);
        }
        rename($staging, $target);
        self::remove($previous);
    }

    private static function wanted(string $path): bool
    {
        return match (true) {
            str_starts_with($path, 'lib/') => preg_match('/\.[ch]$/', $path) === 1,
            str_starts_with($path, 'crypto/includes/') => str_ends_with($path, '.h'),
            default => \in_array($path, ['COPYING', 'crypto/shared.c', 'crypto/shared.h', 'crypto/ossl/ossl.c'], true),
        };
    }

    /** @return list<string> */
    private static function files(string $root): array
    {
        $files = [];
        foreach (self::walk($root, RecursiveIteratorIterator::LEAVES_ONLY) as $item) {
            $files[] = substr($item->getPathname(), \strlen($root) + 1);
        }

        return $files;
    }

    /**
     * @param 0|1|2 $mode
     *
     * @return Generator<int, SplFileInfo>
     */
    private static function walk(string $root, int $mode): Generator
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), $mode) as $item) {
            if ($item instanceof SplFileInfo) {
                yield $item;
            }
        }
    }

    private static function write(string $path, string $content): void
    {
        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0o755, true);
        }
        file_put_contents($path, $content);
    }

    private static function remove(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (self::walk($directory, RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($directory);
    }
}
