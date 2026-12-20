<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Docs;

use FilesystemIterator;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Link\LinkInterface;
use Psr\Link\LinkProviderInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final readonly class BoostGuidelines
{
    public const string PATH = 'resources/boost/guidelines/core.blade.php';

    private const array SECTIONS = ['Quickstart', 'Usage', 'Testing'];

    private const array INTERFACES = [
        'psr/cache-implementation' => [CacheItemPoolInterface::class],
        'psr/clock-implementation' => [ClockInterface::class],
        'psr/container-implementation' => [ContainerInterface::class],
        'psr/event-dispatcher-implementation' => [EventDispatcherInterface::class],
        'psr/http-client-implementation' => [ClientInterface::class],
        'psr/http-factory-implementation' => [RequestFactoryInterface::class, ResponseFactoryInterface::class, ServerRequestFactoryInterface::class, StreamFactoryInterface::class, UploadedFileFactoryInterface::class, UriFactoryInterface::class],
        'psr/http-message-implementation' => [RequestInterface::class, ResponseInterface::class, ServerRequestInterface::class, StreamInterface::class, UriInterface::class],
        'psr/http-server-handler-implementation' => [RequestHandlerInterface::class],
        'psr/http-server-middleware-implementation' => [MiddlewareInterface::class],
        'psr/link-implementation' => [LinkInterface::class, LinkProviderInterface::class],
        'psr/log-implementation' => [LoggerInterface::class],
        'psr/simple-cache-implementation' => [CacheInterface::class],
    ];

    public function __construct(public string $root) {}

    /**
     * @return array<string, string>
     */
    public function files(): array
    {
        $files = [];
        $sources = glob($this->root . '/packages/*/src', GLOB_ONLYDIR);

        foreach (false === $sources ? [] : $sources as $source) {
            $package = basename(dirname($source));

            if (is_file("{$this->root}/packages/{$package}/README.md")) {
                $files["packages/{$package}/" . self::PATH] = $this->guideline($package);
            }
        }

        ksort($files);

        return $files;
    }

    private function guideline(string $package): string
    {
        $readme = (string) file_get_contents("{$this->root}/packages/{$package}/README.md");
        $blocks = ["## psr-components/{$package}", self::pitch($readme), self::snippets(LlmsTxt::demote("packages/{$package}/", self::sections($readme), 1))];
        $practices = $this->practices($package);

        if ([] !== $practices) {
            $blocks[] = "### Best practices\n\n" . implode("\n", $practices);
        }

        return "@verbatim\n" . implode("\n\n", $blocks) . "\n@endverbatim\n";
    }

    private static function pitch(string $readme): string
    {
        $paragraph = [];

        foreach (array_slice(explode("\n", $readme), 1) as $line) {
            if ('' === trim($line) && [] !== $paragraph) {
                break;
            }

            $paragraph[] = trim($line);
        }

        $sentences = preg_split('/(?<=[.!?])\s+/', trim(implode(' ', $paragraph)));
        $kept = array_filter(false === $sentences ? [] : $sentences, static fn(string $sentence): bool => 1 !== preg_match('/\]\([^)]*benchmarks/', $sentence));

        return (string) preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', implode(' ', $kept));
    }

    private static function sections(string $readme): string
    {
        $outside = Markdown::lines($readme);
        $section = null;
        $kept = [];

        foreach (explode("\n", $readme) as $index => $line) {
            if (isset($outside[$index + 1]) && 1 === preg_match('/^## (.+)$/', $line, $heading)) {
                $section = in_array($heading[1], self::SECTIONS, true) ? $heading[1] : null;
            } elseif (isset($outside[$index + 1]) && '---' === $line) {
                $section = null;
            }

            if (null !== $section) {
                $kept[] = $line;
            }
        }

        return rtrim(implode("\n", $kept));
    }

    private static function snippets(string $markdown): string
    {
        $lines = [];
        $heading = '';
        $code = null;

        foreach (explode("\n", $markdown) as $line) {
            if (null !== $code) {
                if ('```' !== $line) {
                    $code[] = $line;

                    continue;
                }

                if ('<?php' === ($code[0] ?? null)) {
                    $code = array_slice($code, '' === ($code[1] ?? null) ? 2 : 1);
                }

                $name = 'Testing' === $heading && 1 === preg_match('/\bnew (Fake\w+)/', implode("\n", $code), $fake) ? "Testing with {$fake[1]}" : $heading;
                array_push($lines, "<code-snippet name=\"{$name}\" lang=\"php\">", ...$code);
                $lines[] = '</code-snippet>';
                $code = null;

                continue;
            }

            if ('```php' === $line) {
                $code = [];

                continue;
            }

            if (1 === preg_match('/^#{3,6} (.+)$/', $line, $matches)) {
                $heading = $matches[1];
            }

            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private function practices(string $package): array
    {
        $directory = "{$this->root}/packages/{$package}";
        $manifest = (array) json_decode((string) file_get_contents("{$directory}/composer.json"), true);
        $provide = is_array($manifest['provide'] ?? null) ? $manifest['provide'] : [];
        $autoload = is_array($manifest['autoload'] ?? null) ? $manifest['autoload'] : [];
        $namespace = (string) array_key_first(is_array($autoload['psr-4'] ?? null) ? $autoload['psr-4'] : []);
        $interfaces = array_map(static fn(string $interface): string => "`{$interface}`", array_merge(...array_values(array_intersect_key(self::INTERFACES, $provide))));
        $practices = [];

        if ([] !== $interfaces && 1 === preg_match('/^PSR-\d+/', is_string($manifest['description'] ?? null) ? $manifest['description'] : '', $psr)) {
            $last = array_pop($interfaces);
            $practices[] = '- Type your code against ' . ([] === $interfaces ? '' : implode(', ', $interfaces) . ' and ') . "{$last} rather than psr-components classes, so any {$psr[0]} implementation can replace this one.";
        }

        $fakes = glob("{$directory}/src/Testing/Fake*.php");

        foreach (false === $fakes ? [] : $fakes as $fake) {
            $practices[] = "- In tests, use `{$namespace}Testing\\" . basename($fake, '.php') . '` instead of a mock, and check what your code did with its `assert*()` methods.';
        }

        if (self::discards("{$directory}/src")) {
            $practices[] = '- Methods marked `#[\\NoDiscard]` return a new instance and leave the original unchanged, so always use their return value.';
        }

        if (is_dir("{$directory}/src/Exceptions")) {
            $practices[] = "- Catch the specific exceptions in `{$namespace}Exceptions`; each message says what went wrong and what to do next.";
        }

        return $practices;
    }

    private static function discards(string $source): bool
    {
        /** @var iterable<SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (str_contains((string) file_get_contents($file->getPathname()), '#[NoDiscard]')) {
                return true;
            }
        }

        return false;
    }
}
