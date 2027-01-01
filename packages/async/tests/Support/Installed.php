<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use RuntimeException;

final class Installed
{
    /** @return array{int, string, string} */
    public static function run(string $package, string $body, string ...$arguments): array
    {
        $root = dirname(__DIR__, 4);
        $files = [];

        try {
            $file = $files[] = self::temporary();
            $stdout = $files[] = self::temporary();
            $stderr = $files[] = self::temporary();
            file_put_contents($file, self::prelude(self::map($root, $package)) . $body . "\n");
            $command = [PHP_BINARY, '-d', 'openssl.cafile=', '-d', 'openssl.capath=', '-d', 'memory_limit=' . ini_get('memory_limit'), '-d', 'zend.assertions=' . ini_get('zend.assertions'), $file, ...$arguments];
            $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']], $pipes);

            if ($process === false) {
                throw new RuntimeException('The installed script could not be started.');
            }

            $status = proc_close($process);

            return [$status, (string) file_get_contents($stdout), (string) file_get_contents($stderr)];
        } finally {
            foreach ($files as $path) {
                unlink($path);
            }
        }
    }

    /** @return array<string, list<string>> */
    private static function map(string $root, string $package): array
    {
        $map = [];
        $pending = [$package];
        $seen = [];

        while (($name = array_pop($pending)) !== null) {
            if (isset($seen[$name])) {
                continue;
            }

            $seen[$name] = true;
            $manifest = self::manifest($root . '/packages/' . $name);
            $map = self::autoload($map, $root . '/packages/' . $name, $manifest);

            foreach (array_keys($manifest['require'] ?? []) as $required) {
                if (str_starts_with($required, 'psr-components/')) {
                    $pending[] = substr($required, strlen('psr-components/'));
                }
            }
        }

        foreach (glob($root . '/vendor/psr/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $map = self::autoload($map, $directory, self::manifest($directory));
        }

        return $map;
    }

    /** @return array{require?: array<string, string>, autoload?: array{psr-4?: array<string, string|list<string>>}} */
    private static function manifest(string $directory): array
    {
        /** @var array{require?: array<string, string>, autoload?: array{psr-4?: array<string, string|list<string>>}} */
        return json_decode((string) file_get_contents($directory . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, list<string>> $map
     * @param array{require?: array<string, string>, autoload?: array{psr-4?: array<string, string|list<string>>}} $manifest
     * @return array<string, list<string>>
     */
    private static function autoload(array $map, string $directory, array $manifest): array
    {
        foreach ($manifest['autoload']['psr-4'] ?? [] as $prefix => $paths) {
            foreach ((array) $paths as $path) {
                $map[$prefix][] = $directory . '/' . rtrim($path, '/') . '/';
            }
        }

        return $map;
    }

    /** @param array<string, list<string>> $map */
    private static function prelude(array $map): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nspl_autoload_register(static function (string \$class): void {\n    foreach (" . var_export($map, true) . " as \$prefix => \$directories) {\n        if (!str_starts_with(\$class, \$prefix)) {\n            continue;\n        }\n\n        foreach (\$directories as \$directory) {\n            \$file = \$directory . str_replace('\\\\', '/', substr(\$class, strlen(\$prefix))) . '.php';\n\n            if (is_file(\$file)) {\n                require \$file;\n\n                return;\n            }\n        }\n    }\n});\n\n";
    }

    private static function temporary(): string
    {
        return tempnam(sys_get_temp_dir(), 'async-installed-') ?: throw new RuntimeException('No temporary file for the installed script.');
    }
}
