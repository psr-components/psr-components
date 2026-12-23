<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Docs;

final readonly class Links
{
    private const string REPOSITORY = 'https://github.com/psr-components/psr-components/blob/main/';

    public function __construct(public string $root) {}

    /**
     * @return list<string>
     */
    public function files(): array
    {
        $files = [];

        foreach (['README.md', 'AGENTS.md', 'CONTRIBUTING.md', 'CHANGELOG.md', 'VERSIONING.md', 'SECURITY.md', 'UPGRADE.md'] as $path) {
            if (is_file($this->root . '/' . $path)) {
                $files[] = $path;
            }
        }

        foreach (['docs/*.md', 'extensions/*/README.md', 'packages/*/README.md', 'packages/*/docs/*.md'] as $pattern) {
            $paths = glob($this->root . '/' . $pattern);

            foreach (false === $paths ? [] : $paths as $path) {
                $files[] = substr($path, strlen($this->root) + 1);
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @return list<Link>
     */
    public function in(string $file): array
    {
        $links = [];

        foreach (Markdown::lines((string) file_get_contents($this->root . '/' . $file)) as $number => $line) {
            $line = (string) preg_replace('/(`+).*?\1/', '', $line);
            $targets = [];

            if (1 === preg_match('/^ {0,3}\[[^\]]+\]:/', $line)) {
                if (1 === preg_match('/^ {0,3}\[(?!\^)[^\]]+\]:\s*(<[^>]*>|\S+)/', $line, $definition)) {
                    $targets[] = $definition[1];
                }
            } else {
                preg_match_all('/\]\(\s*(<[^>]*>|(?:[^\s()]|\([^\s()]*\))+)(?:\s+(?:"[^"]*"|\'[^\']*\'))?\s*\)/', $line, $matches);
                $targets = $matches[1];
            }

            foreach ($targets as $target) {
                $target = trim($target, '<>');

                if (!str_starts_with($target, 'mailto:')) {
                    $links[] = new Link($file, $number, $target);
                }
            }
        }

        return $links;
    }

    /**
     * @return list<string>
     */
    public function check(): array
    {
        $problems = [];

        foreach ($this->files() as $file) {
            foreach ($this->in($file) as $link) {
                $problem = $this->problem($link);

                if (null !== $problem) {
                    $problems[] = "{$link->file}:{$link->line}: {$problem}";
                }
            }
        }

        return $problems;
    }

    private function problem(Link $link): ?string
    {
        if (1 === preg_match('/^[a-z][a-z0-9+.-]*:/i', $link->target)) {
            return null;
        }

        $parts = explode('#', $link->target, 2);
        $fragment = $parts[1] ?? '';
        $resolved = '' === $parts[0] ? $link->file : self::resolve(dirname($link->file), rawurldecode($parts[0]));

        if (null === $resolved) {
            return "\"{$link->target}\" does not exist.";
        }

        if (1 === preg_match('#^(?:extensions|packages)/[^/]+/#', $link->file, $package) && !str_starts_with($resolved . '/', $package[0])) {
            $suggestion = self::REPOSITORY . $resolved . ('' === $fragment ? '' : "#{$fragment}");

            return "\"{$link->target}\" leaves the package, so it breaks in the split repository. Use {$suggestion} instead.";
        }

        if (!file_exists($this->root . '/' . $resolved)) {
            return "\"{$link->target}\" does not exist.";
        }

        if ('' !== $fragment && str_ends_with($resolved, '.md') && !in_array($fragment, Anchors::of((string) file_get_contents($this->root . '/' . $resolved)), true)) {
            return "\"{$link->target}\" has no heading with that anchor.";
        }

        return null;
    }

    private static function resolve(string $directory, string $path): ?string
    {
        $segments = [];

        foreach (explode('/', ('.' === $directory ? '' : $directory . '/') . $path) as $segment) {
            if ('' === $segment || '.' === $segment) {
                continue;
            }

            if ('..' === $segment) {
                if ([] === $segments) {
                    return null;
                }

                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return implode('/', $segments);
    }
}
