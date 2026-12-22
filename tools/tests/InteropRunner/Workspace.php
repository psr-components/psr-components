<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Tests\InteropRunner;

use PsrComponents\Tools\InteropRunner\Client;

final class Workspace
{
    /** @var list<self> */
    private static array $created = [];

    /** @var list<string> */
    public array $lines = [];

    private function __construct(public readonly string $root, public readonly string $www, public readonly string $downloads) {}

    public static function create(): self
    {
        $root = sys_get_temp_dir() . '/psr-components-interop-' . bin2hex(random_bytes(6));
        mkdir($root . '/www', 0o700, true);
        mkdir($root . '/downloads', 0o700, true);
        $workspace = new self($root, $root . '/www', $root . '/downloads');
        self::$created[] = $workspace;

        return $workspace;
    }

    public static function removeAll(): void
    {
        foreach (self::$created as $workspace) {
            $workspace->remove();
        }

        self::$created = [];
    }

    public function serve(string $name, string $content): void
    {
        file_put_contents($this->www . '/' . $name, $content);
    }

    /** @param array<string, string> $environment */
    public function run(array $environment, ?float $timeout = null): int
    {
        $log = function (string $line): void {
            $this->lines[] = $line;
        };

        return ($timeout === null ? new Client($log) : new Client($log, $timeout))->run($environment + ['DOWNLOADS' => $this->downloads]);
    }

    public function downloaded(string $name): ?string
    {
        $path = $this->downloads . '/' . $name;

        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    /** @param list<string> $names */
    public function intact(array $names): bool
    {
        foreach ($names as $name) {
            $downloaded = $this->downloads . '/' . $name;

            if (!is_file($downloaded) || md5_file($downloaded) !== md5_file($this->www . '/' . $name)) {
                return false;
            }
        }

        return true;
    }

    private function remove(): void
    {
        foreach (['www', 'downloads'] as $directory) {
            array_map(unlink(...), glob($this->root . '/' . $directory . '/*') ?: []);
            rmdir($this->root . '/' . $directory);
        }

        array_map(unlink(...), glob($this->root . '/*') ?: []);
        rmdir($this->root);
    }
}
