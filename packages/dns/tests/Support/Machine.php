<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Tests\Support;

use PsrComponents\Dns\Internal\Platform;

final class Machine
{
    /** @var list<string> */
    private static array $directories = [];

    private static string $current = '';

    /** @param array<string, string> $environment */
    public static function make(string $family = 'Linux', ?string $resolvConf = null, ?string $hosts = null, int $port = 53, array $environment = [], ?string $mdns = null, ?string $resolved = null): Platform
    {
        self::fresh();

        if ($resolvConf !== null) {
            file_put_contents(self::path('resolv.conf'), $resolvConf);
        }

        if ($hosts !== null) {
            file_put_contents(self::path('hosts'), $hosts);
        }

        return new Platform($family, $mdns ?? self::path('mdns.sock'), $resolved ?? self::path('resolved.sock'), self::path('resolv.conf'), self::path('hosts'), $port, $environment);
    }

    public static function path(string $file): string
    {
        if (self::$current === '') {
            self::fresh();
        }

        return self::$current . '/' . $file;
    }

    private static function fresh(): void
    {
        self::$current = sys_get_temp_dir() . '/dns-machine-' . bin2hex(random_bytes(6));
        mkdir(self::$current, 0o700);
        self::$directories[] = self::$current;
    }

    public static function clean(): void
    {
        foreach (self::$directories as $directory) {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }

            rmdir($directory);
        }

        self::$directories = [];
        self::$current = '';
    }
}
