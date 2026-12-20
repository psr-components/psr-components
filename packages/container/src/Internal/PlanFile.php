<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

use ParseError;
use PsrComponents\Container\Exceptions\PlanFileNotReadable;
use PsrComponents\Container\Exceptions\PlanFileNotWritable;

/**
 * @internal
 */
final class PlanFile
{
    private const string ABSOLUTE = '~^(?:[A-Za-z][A-Za-z0-9+.-]*:)?[/\\\\]~';

    /**
     * @return array<class-string, array{bool, bool, list<array{string, ?string, string, bool}>}>
     */
    public static function read(string $path, ?int $uid = null, string $os = PHP_OS_FAMILY): array
    {
        $path = self::absolute($path);
        $real = realpath($path);

        if ($real === false) {
            throw new PlanFileNotReadable($path, 'it does not exist or cannot be read');
        }

        if ($os !== 'Windows') {
            self::trust($path, $real, $uid ?? self::uid());
        }

        set_error_handler(static fn(): bool => true);

        try {
            $plans = include $real;
        } catch (ParseError $failure) {
            throw new PlanFileNotReadable($path, 'it is not valid PHP: ' . $failure->getMessage());
        } finally {
            restore_error_handler();
        }

        if ($plans === false) {
            throw new PlanFileNotReadable($path, 'it does not exist or cannot be read');
        }

        if (!\is_array($plans)) {
            throw new PlanFileNotReadable($path, \sprintf('it returns %s, not an array of plans', get_debug_type($plans)));
        }

        /** @var array<class-string, array{bool, bool, list<array{string, ?string, string, bool}>}> $plans */
        return $plans;
    }

    /**
     * @param array<class-string, array{bool, bool, list<array{string, ?string, string, bool}>}> $plans
     */
    public static function write(string $path, array $plans): void
    {
        $path = self::absolute($path);
        $directory = \dirname($path);

        if (!is_dir($directory) || !is_writable($directory)) {
            throw new PlanFileNotWritable($path, 'its directory does not exist or is not writable');
        }

        $temporary = $directory . '/.plans-' . bin2hex(random_bytes(8)) . '.php';
        $code = "<?php\n\nreturn " . var_export($plans, true) . ";\n";
        set_error_handler(static fn(): bool => true);

        try {
            $written = file_put_contents($temporary, $code) === \strlen($code) && chmod($temporary, 0o644 & ~umask()) && rename($temporary, $path);
        } finally {
            restore_error_handler();
        }

        if (!$written) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new PlanFileNotWritable($path, 'the file could not be written in full or put in place');
        }

        opcache_invalidate($path, true);
    }

    public static function uid(bool $posix = true): int
    {
        if ($posix && \function_exists('posix_geteuid')) {
            return posix_geteuid();
        }

        $file = tempnam(sys_get_temp_dir(), 'plans');
        $owner = \is_string($file) ? fileowner($file) : false;

        if (\is_string($file)) {
            unlink($file);
        }

        return \is_int($owner) ? $owner : -1;
    }

    private static function absolute(string $path): string
    {
        $directory = getcwd();

        return preg_match(self::ABSOLUTE, $path) === 1 || $directory === false ? $path : $directory . '/' . $path;
    }

    private static function trust(string $path, string $real, int $uid): void
    {
        $directory = \dirname($real);
        $checks = [[$directory, \sprintf('its directory "%s"', $directory)], [$real, 'it']];
        $linked = (string) realpath(\dirname($path));

        if ($linked !== $directory) {
            $checks[] = [$linked, \sprintf('the directory "%s" that links to it', $linked)];
        }

        foreach ($checks as [$checked, $subject]) {
            $owner = fileowner($checked);
            $mode = fileperms($checked);

            if ($owner !== $uid && $owner !== 0) {
                throw new PlanFileNotReadable($path, \sprintf('%s belongs to %s, not to the user PHP runs as (%d) or root, so another user could have written its code; write the plans as user %d, or give the file and its directory to that user or root', $subject, $owner === false ? 'an unknown user' : 'user ' . $owner, $uid, $uid));
            }

            if ($mode === false || ($mode & 0o022) !== 0) {
                throw new PlanFileNotReadable($path, \sprintf('%s can be written by other users, so one of them could change its code; remove the write permission for its group and others with chmod go-w', $subject));
            }
        }
    }
}
