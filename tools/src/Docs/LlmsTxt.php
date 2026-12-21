<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Docs;

final readonly class LlmsTxt
{
    private const string RAW = 'https://raw.githubusercontent.com/psr-components/psr-components/main/';

    private const string BLOB = 'https://github.com/psr-components/psr-components/blob/main/';

    public function __construct(public string $root) {}

    public function index(): string
    {
        $paragraphs = $this->paragraphs();
        $packages = [];

        foreach ($this->packages() as $package) {
            $packages[] = self::entry("psr-components/{$package}", "packages/{$package}/README.md", $this->description($package));

            foreach ($this->docs($package) as $path) {
                $markdown = (string) file_get_contents("{$this->root}/{$path}");
                $packages[] = self::entry(
                    "psr-components/{$package}: " . (Markdown::headings($markdown, 1)[0] ?? basename($path, '.md')),
                    $path,
                    (string) preg_replace('/\s*\n\s*/', ' ', self::intro($markdown)[0] ?? ''),
                );
            }
        }

        return $this->header() . "\n" . ($paragraphs[1] ?? '') . "\n\n## Packages\n\n" . implode("\n", $packages) . "\n\n## Optional\n\n"
            . '- [Benchmarks](' . self::RAW . "docs/benchmarks.md): How each package's speed compares with the most widely used implementations of its PSR, and which comparisons CI gates.\n"
            . '- [Contributing](' . self::RAW . "CONTRIBUTING.md): How to set up the monorepo, the rules every package follows, and how releases work.\n"
            . '- [Changelog](' . self::RAW . "CHANGELOG.md): Every release of every package, newest first.\n";
    }

    public function full(): string
    {
        $sections = [];

        foreach ($this->packages() as $package) {
            $sections[] = self::demote("packages/{$package}/", (string) file_get_contents("{$this->root}/packages/{$package}/README.md"), 1);

            foreach ($this->docs($package) as $path) {
                $sections[] = self::demote(dirname($path) . '/', (string) file_get_contents("{$this->root}/{$path}"), 2);
            }

            $reference = is_dir("{$this->root}/packages/{$package}/src") ? ApiReference::of("{$this->root}/packages/{$package}/src") : '';

            if ('' !== $reference) {
                $sections[] = "### API reference\n\nGenerated from `src/`: every public type outside `Internal` namespaces, with its public constants, enum cases, properties and method signatures.\n\n{$reference}";
            }
        }

        return $this->header() . "\n" . implode("\n\n", $sections) . "\n";
    }

    private static function entry(string $title, string $path, string $description): string
    {
        return "- [{$title}](" . self::RAW . "{$path})" . ('' === $description ? '' : ": {$description}");
    }

    /**
     * @return list<string>
     */
    private function docs(string $package): array
    {
        $paths = glob("{$this->root}/packages/{$package}/docs/*.md");
        $paths = array_map(fn(string $path): string => substr($path, strlen($this->root) + 1), false === $paths ? [] : $paths);
        sort($paths);

        return $paths;
    }

    private function header(): string
    {
        $summary = (string) preg_replace('/\s*\n\s*/', ' ', $this->paragraphs()[0] ?? '');

        return "# psr-components\n\n> " . str_replace('**', '', $summary) . "\n";
    }

    /**
     * @return list<string>
     */
    private function paragraphs(): array
    {
        return self::intro((string) file_get_contents($this->root . '/README.md'));
    }

    /**
     * @return list<string>
     */
    private static function intro(string $markdown): array
    {
        $intro = [];

        foreach (Markdown::lines($markdown) as $line) {
            if (1 === preg_match('/^ {0,3}#{1,6}[ \t]/', $line)) {
                if ([] !== $intro) {
                    break;
                }

                $intro[] = '';

                continue;
            }

            if ([] !== $intro) {
                $intro[] = $line;
            }
        }

        $blocks = preg_split('/\n[ \t]*\n/', implode("\n", $intro));

        return array_values(array_filter(
            array_map(trim(...), false === $blocks ? [] : $blocks),
            static fn(string $block): bool => '' !== trim((string) preg_replace('/\[!\[[^\]]*\]\([^)]*\)\]\([^)]*\)|!\[[^\]]*\]\([^)]*\)/', '', $block)),
        ));
    }

    /**
     * @return list<string>
     */
    private function packages(): array
    {
        $readmes = glob($this->root . '/packages/*/README.md');
        $packages = array_map(static fn(string $path): string => basename(dirname($path)), false === $readmes ? [] : $readmes);
        sort($packages);

        return $packages;
    }

    private function description(string $package): string
    {
        $manifest = (array) json_decode((string) file_get_contents("{$this->root}/packages/{$package}/composer.json"), true);

        return isset($manifest['description']) && is_string($manifest['description']) ? $manifest['description'] : '';
    }

    public static function demote(string $base, string $markdown, int $levels): string
    {
        $lines = explode("\n", $markdown);

        foreach (Markdown::lines($markdown) as $number => $line) {
            $line = (string) preg_replace_callback(
                '/^( {0,3})(#{1,6})(?=[ \t]|$)/',
                static fn(array $matches): string => $matches[1] . str_repeat('#', min(6, strlen($matches[2]) + $levels)),
                $line,
            );

            if (1 === preg_match('/^( {0,3}\[(?!\^)[^\]]+\]:\s*)(<[^>]*>|\S+)(.*)$/', $line, $definition)) {
                $lines[$number - 1] = $definition[1] . self::absolute($base, $definition[2]) . $definition[3];

                continue;
            }

            $lines[$number - 1] = (string) preg_replace_callback(
                '/(`+).*?\1|(\]\(\s*)(<[^>]*>|(?:[^\s()]|\([^\s()]*\))+)/',
                static fn(array $matches): string => isset($matches[3]) ? $matches[2] . self::absolute($base, $matches[3]) : $matches[0],
                $line,
            );
        }

        return rtrim(implode("\n", $lines));
    }

    private static function absolute(string $base, string $target): string
    {
        $bare = trim($target, '<>');

        if (str_starts_with($bare, '#') || 1 === preg_match('/^[a-z][a-z0-9+.-]*:/i', $bare)) {
            return $target;
        }

        $segments = [];

        foreach (explode('/', $base . $bare) as $segment) {
            if ('..' === $segment) {
                array_pop($segments);
            } elseif ('.' !== $segment) {
                $segments[] = $segment;
            }
        }

        return self::BLOB . implode('/', $segments);
    }
}
