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
            $description = $this->description($package);
            $packages[] = "- [psr-components/{$package}](" . self::RAW . "packages/{$package}/README.md)" . ('' === $description ? '' : ": {$description}");
        }

        return $this->header() . "\n" . ($paragraphs[1] ?? '') . "\n\n## Packages\n\n" . implode("\n", $packages) . "\n\n## Optional\n\n"
            . '- [Contributing](' . self::RAW . "CONTRIBUTING.md): How to set up the monorepo, the rules every package follows, and how releases work.\n"
            . '- [Changelog](' . self::RAW . "CHANGELOG.md): Every release of every package, newest first.\n";
    }

    public function full(): string
    {
        $readmes = array_map(
            fn(string $package): string => self::demote($package, (string) file_get_contents("{$this->root}/packages/{$package}/README.md")),
            $this->packages(),
        );

        return $this->header() . "\n" . implode("\n\n", $readmes) . "\n";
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
        $intro = [];

        foreach (Markdown::lines((string) file_get_contents($this->root . '/README.md')) as $line) {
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

        return array_values(array_filter(array_map(trim(...), false === $blocks ? [] : $blocks), static fn(string $block): bool => '' !== $block));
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

    private static function demote(string $package, string $markdown): string
    {
        $lines = explode("\n", $markdown);

        foreach (Markdown::lines($markdown) as $number => $line) {
            $line = (string) preg_replace('/^( {0,3})(#{1,5})(?=[ \t]|$)/', '$1$2#', $line);

            if (1 === preg_match('/^( {0,3}\[(?!\^)[^\]]+\]:\s*)(<[^>]*>|\S+)(.*)$/', $line, $definition)) {
                $lines[$number - 1] = $definition[1] . self::absolute($package, $definition[2]) . $definition[3];

                continue;
            }

            $lines[$number - 1] = (string) preg_replace_callback(
                '/(`+).*?\1|(\]\(\s*)(<[^>]*>|(?:[^\s()]|\([^\s()]*\))+)/',
                static fn(array $matches): string => isset($matches[3]) ? $matches[2] . self::absolute($package, $matches[3]) : $matches[0],
                $line,
            );
        }

        return rtrim(implode("\n", $lines));
    }

    private static function absolute(string $package, string $target): string
    {
        $bare = trim($target, '<>');

        if (str_starts_with($bare, '#') || 1 === preg_match('/^[a-z][a-z0-9+.-]*:/i', $bare)) {
            return $target;
        }

        return self::BLOB . "packages/{$package}/" . (str_starts_with($bare, './') ? substr($bare, 2) : $bare);
    }
}
