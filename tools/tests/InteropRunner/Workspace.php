<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Tests\InteropRunner;

use Closure;
use FilesystemIterator;
use PsrComponents\Dns\ResolverInterface;
use PsrComponents\Tools\InteropRunner\Client;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class Workspace
{
    /** @var list<self> */
    private static array $created = [];

    /** @var list<string> */
    public array $lines = [];

    public ?Closure $observe = null;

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
        $path = $this->www . '/' . $name;
        is_dir(\dirname($path)) || mkdir(\dirname($path), 0o700, true);
        file_put_contents($path, $content);
    }

    /** @param array<string, string> $environment */
    public function run(array $environment, ?float $timeout = null, ?ResolverInterface $resolver = null): int
    {
        $log = function (string $line): void {
            $this->lines[] = $line;
            ($this->observe)?->__invoke($line);
        };

        return ($timeout === null ? new Client($log, resolver: $resolver) : new Client($log, $timeout, resolver: $resolver))->run($environment + ['DOWNLOADS' => $this->downloads]);
    }

    public function outcome(string $url): ?string
    {
        foreach ($this->lines as $line) {
            if (str_starts_with($line, $url . ': ')) {
                return substr($line, \strlen($url) + 2);
            }
        }

        return null;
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
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($this->root);
    }
}
