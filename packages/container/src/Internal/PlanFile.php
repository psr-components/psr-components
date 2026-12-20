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

    private const int HOPS = 40;

    private const string NO_DIRECTORY = 'it is a relative path and PHP cannot tell the current directory, which may have been removed; pass an absolute path';

    /**
     * @return array{array<class-string, array{bool, bool, list<array{string, ?string, string, bool}>}>, ?class-string<CompiledPlans>}
     */
    public static function read(string $path, ?int $uid = null, string $os = PHP_OS_FAMILY): array
    {
        $path = self::absolute($path) ?? throw new PlanFileNotReadable($path, self::NO_DIRECTORY);

        if (str_contains($path, "\0")) {
            throw new PlanFileNotReadable($path, 'its path holds a NUL byte, which no file name can contain');
        }

        $uid ??= self::uid();
        $real = realpath($os === 'Windows' ? $path : self::resolve($path, $uid));

        if ($real === false) {
            throw new PlanFileNotReadable($path, 'it does not exist or cannot be read');
        }

        if ($os !== 'Windows') {
            self::trust($path, $real, 'it', [], $uid);
            self::trust($path, \dirname($real), 'its directory "%s"', [\dirname($real)], $uid);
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

        if (\is_array($plans)) {
            /** @var array<class-string, array{bool, bool, list<array{string, ?string, string, bool}>}> $plans */
            return [$plans, null];
        }

        if (!\is_string($plans) || !class_exists($plans, false) || !is_subclass_of($plans, CompiledPlans::class)) {
            throw new PlanFileNotReadable($path, \sprintf('it returns %s, not an array of plans', get_debug_type($plans)));
        }

        return [$plans::recipes(), $plans];
    }

    /**
     * @param array<class-string, array{bool, bool, list<array{string, ?string, string, bool}>}> $plans
     * @param array<string, Alias|Factory|Instance|Autowired> $definitions
     */
    public static function write(string $path, array $plans, array $definitions = [], ?string $class = null): void
    {
        $path = self::absolute($path) ?? throw new PlanFileNotWritable($path, self::NO_DIRECTORY);

        if ($class !== null && !Compiler::named(ltrim($class, '\\'))) {
            throw new PlanFileNotWritable($path, \sprintf('"%s" is not a class name; pass one such as App\\ContainerPlans', $class));
        }

        $directory = \dirname($path);

        if (!is_dir($directory) || !is_writable($directory)) {
            throw new PlanFileNotWritable($path, 'its directory does not exist or is not writable');
        }

        $temporary = $directory . '/.plans-' . bin2hex(random_bytes(8)) . '.php';
        $code = Compiler::compile($plans, $definitions, $class === null ? null : ltrim($class, '\\'));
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

    /**
     * @return array{array<class-string, array{bool, bool, list<array{string, ?string, string, bool}>}>, class-string<CompiledPlans>}
     */
    public static function load(string $class): array
    {
        $name = ltrim($class, '\\');

        if (!class_exists($name)) {
            throw new PlanFileNotReadable($class, 'no class by that name can be loaded; write it with writePlans() and its class argument into a file the autoloader finds');
        }

        if (!is_subclass_of($name, CompiledPlans::class)) {
            throw new PlanFileNotReadable($class, 'it is not a class that writePlans() wrote; write it again with writePlans() and its class argument');
        }

        return [$name::recipes(), $name];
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

    private static function absolute(string $path): ?string
    {
        if (preg_match(self::ABSOLUTE, $path) === 1) {
            return $path;
        }

        $directory = getcwd();

        return $directory === false ? null : $directory . '/' . $path;
    }

    private static function resolve(string $path, int $uid): string
    {
        $pending = array_reverse(self::parts($path));
        $resolved = '';
        $hops = 0;

        while ($pending !== []) {
            $part = array_pop($pending);

            if ($part === '..') {
                $resolved = rtrim(\dirname($resolved), '/');

                continue;
            }

            $candidate = $resolved . '/' . $part;
            $directory = $resolved === '' ? '/' : $resolved;
            self::traverse($path, $directory, $candidate, $uid);

            if (!is_link($candidate)) {
                $resolved = $candidate;

                continue;
            }

            if (++$hops > self::HOPS) {
                throw new PlanFileNotReadable($path, \sprintf('it is reached through too many symbolic links, more than %d, or a loop of them', self::HOPS));
            }

            self::trust($path, $directory, 'the directory "%s" holding the symbolic link "%s"', [$directory, $part], $uid);
            $target = (string) readlink($candidate);

            foreach (array_reverse(self::parts($target)) as $next) {
                $pending[] = $next;
            }

            if (str_starts_with($target, '/')) {
                $resolved = '';
            }
        }

        return $resolved === '' ? '/' : $resolved;
    }

    /**
     * @return list<string>
     */
    private static function parts(string $path): array
    {
        $parts = [];

        foreach (explode('/', $path) as $part) {
            if ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return $parts;
    }

    private static function traverse(string $path, string $directory, string $candidate, int $uid): void
    {
        $mode = is_dir($directory) ? fileperms($directory) : false;

        if ($mode === false) {
            return;
        }

        self::own($path, $directory, 'the directory "%s" on its path', [$directory], $uid);

        if (($mode & 0o022) === 0) {
            return;
        }

        if (($mode & 0o1000) === 0) {
            throw new PlanFileNotReadable($path, \sprintf('the directory "%s" on its path can be written by other users, so one of them could swap what lies below it before PHP includes the file; remove the write permission for its group and others with chmod go-w, or keep only sticky directories, such as /tmp, that belong to root or to the user PHP runs as (%d) on the path', $directory, $uid));
        }

        if (is_link($candidate) || (!is_dir($candidate) && !is_file($candidate) && !file_exists($candidate))) {
            return;
        }

        self::own($path, $candidate, '"%s", in the shared directory "%s",', [$candidate, $directory], $uid);
    }

    /**
     * @param list<string> $values
     */
    private static function trust(string $path, string $checked, string $subject, array $values, int $uid): void
    {
        self::own($path, $checked, $subject, $values, $uid);
        $mode = fileperms($checked);

        if ($mode === false || ($mode & 0o022) !== 0) {
            throw new PlanFileNotReadable($path, \sprintf('%s can be written by other users, so one of them could change its code; remove the write permission for its group and others with chmod go-w', \sprintf($subject, ...$values)));
        }
    }

    /**
     * @param list<string> $values
     */
    private static function own(string $path, string $checked, string $subject, array $values, int $uid): void
    {
        $owner = fileowner($checked);

        if ($owner !== $uid && $owner !== 0) {
            throw new PlanFileNotReadable($path, \sprintf('%s belongs to %s, not to the user PHP runs as (%d) or root, so that user could change its code or rename what lies below it before PHP includes the file; write the plans as user %d, or give the file and every directory on its path to that user or root', \sprintf($subject, ...$values), $owner === false ? 'an unknown user' : 'user ' . $owner, $uid, $uid));
        }
    }
}
