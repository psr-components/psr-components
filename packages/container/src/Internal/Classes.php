<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use SplFileInfo;

/**
 * @internal
 */
final class Classes
{
    /**
     * @return list<class-string>
     */
    public static function under(string $namespace): array
    {
        $found = [];

        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            foreach (array_keys($loader->getClassMap()) as $class) {
                if (str_starts_with($class, $namespace)) {
                    $found[$class] = true;
                }
            }

            foreach ($loader->getPrefixesPsr4() as $prefix => $directories) {
                foreach ($directories as $directory) {
                    if (str_starts_with($namespace, $prefix)) {
                        $relative = substr($namespace, \strlen($prefix));
                        $found += self::scan($directory . '/' . str_replace('\\', '/', $relative), $namespace);
                    } elseif (str_starts_with($prefix, $namespace)) {
                        $found += self::scan($directory, $prefix);
                    }
                }
            }
        }

        $classes = array_keys(array_filter($found, static fn(bool $_, string $class): bool => class_exists($class) || interface_exists($class) || enum_exists($class), ARRAY_FILTER_USE_BOTH));
        sort($classes);

        return $classes;
    }

    /**
     * @return array<string, true>
     */
    private static function scan(string $directory, string $namespace): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $found = [];
        $files = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)), '/\.php$/');

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $name = $file->getBasename('.php');
            $relative = substr($file->getPath(), \strlen(rtrim($directory, '/')));
            $class = $namespace . ltrim(str_replace('/', '\\', $relative) . '\\', '\\') . $name;
            $source = (string) file_get_contents($file->getPathname());

            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1 && preg_match('/\b(?:class|interface|enum)\s+' . preg_quote($name, '/') . '\b/', $source) === 1) {
                $found[$class] = true;
            }
        }

        return $found;
    }
}
