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
    /**
     * @return array<class-string, array{bool, bool, list<array{string, ?string, string, bool}>}>
     */
    public static function read(string $path): array
    {
        set_error_handler(static fn(): bool => true);

        try {
            $plans = include $path;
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
        $directory = \dirname($path);

        if (!is_dir($directory) || !is_writable($directory)) {
            throw new PlanFileNotWritable($path, 'its directory does not exist or is not writable');
        }

        $temporary = $directory . '/.plans-' . bin2hex(random_bytes(8)) . '.php';
        $code = "<?php\n\nreturn " . var_export($plans, true) . ";\n";
        set_error_handler(static fn(): bool => true);

        try {
            $written = file_put_contents($temporary, $code) === \strlen($code) && chmod($temporary, 0o644) && rename($temporary, $path);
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
}
