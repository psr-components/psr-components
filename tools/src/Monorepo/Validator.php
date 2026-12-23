<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Monorepo;

use FilesystemIterator;
use JsonException;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\ParserFactory;
use PsrComponents\Tools\Docs\Markdown;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final readonly class Validator
{
    private const array LICENSE = ['MIT', 'Apache-2.0'];

    private const string PHP = '^8.5';

    private const string DEPENDENCY = '/^(php|ext-[a-z0-9_]+|psr\/[a-z0-9-]+|psr-components\/[a-z0-9-]+)$/';

    private const string TEMPLATE = 'tools/templates/close-pull-request.yml';

    private const string WORKFLOW = '.github/workflows/close-pull-request.yml';

    private const string CI = '.github/workflows/ci.yml';

    private const array SECTIONS = ['Installation', 'Quickstart', 'Usage', 'Testing', 'Errors'];

    private const array REQUIRED_SECTIONS = ['Installation' => null, 'Quickstart' => 'src', 'Testing' => 'src/Testing', 'Errors' => 'src/Exceptions'];

    private const array OPTIONAL_SECTIONS = ['Quickstart', 'Usage', 'Testing'];

    private const array ERRORS_COLUMNS = ['Exception', 'Thrown when'];

    public function __construct(public string $root) {}

    /**
     * @return list<Violation>
     */
    public function validate(): array
    {
        $rootManifest = self::decode($this->root . '/composer.json') ?? [];
        $alias = self::branchAlias($rootManifest);
        $manifests = [];

        foreach ($this->packages() as $package) {
            $manifests[$package] = self::decode("{$this->root}/packages/{$package}/composer.json");
        }

        $namespaces = [];

        foreach ($manifests as $package => $manifest) {
            if (null !== $manifest) {
                foreach (array_keys(self::psr4($manifest)) as $namespace) {
                    $namespaces[(string) $namespace][] = $package;
                }
            }
        }

        $extensions = $this->extensions();
        $matrix = $this->matrix();
        $extensionEntries = array_map(static fn(string $extension): string => "ext-{$extension}", $extensions);
        $published = array_values(array_diff(array_keys($matrix), $extensionEntries));
        $metapackages = array_keys(array_filter($manifests, static fn(?array $manifest): bool => 'metapackage' === ($manifest['type'] ?? null)));
        $violations = [];

        foreach ($manifests as $package => $manifest) {
            if (null === $manifest) {
                $violations[] = new Violation($package, 'json', 'composer.json is missing or is not valid JSON.');

                continue;
            }

            array_push(
                $violations,
                ...$this->checkPackage($package, $manifest, $rootManifest, $alias, array_keys($manifests), $namespaces, $metapackages, $published),
            );
        }

        $required = [];

        foreach ($metapackages as $metapackage) {
            $required[$metapackage] = array_keys(self::map($manifests[$metapackage]['require'] ?? null));
        }

        foreach ($extensions as $extension) {
            array_push($violations, ...$this->checkExtension($extension, $alias, $matrix, $required));
        }

        return $violations;
    }

    /**
     * @param array<string, string|null> $matrix
     * @param array<string, list<array-key>> $required
     *
     * @return list<Violation>
     */
    private function checkExtension(string $extension, ?string $alias, array $matrix, array $required): array
    {
        $directory = "{$this->root}/extensions/{$extension}";
        $label = "extensions/{$extension}";
        $manifest = self::decode("{$directory}/composer.json");

        if (null === $manifest) {
            return [new Violation($label, 'json', 'composer.json is missing or is not valid JSON.')];
        }

        $found = [];
        $add = static function (string $rule, string $message) use (&$found, $label): void {
            $found[] = new Violation($label, $rule, $message);
        };

        if ("psr-components/ext-{$extension}" !== ($manifest['name'] ?? null)) {
            $add('name', "Package name must be \"psr-components/ext-{$extension}\"; found " . self::show($manifest['name'] ?? null) . '.');
        }

        if ('php-ext' !== ($manifest['type'] ?? null)) {
            $add('type', 'Type must be "php-ext"; found ' . self::show($manifest['type'] ?? null) . '.');
        }

        $name = self::string(self::map($manifest['php-ext'] ?? null)['extension-name'] ?? null);

        if ("psr_{$extension}" !== $name) {
            $add('extension-name', "php-ext.extension-name must be \"psr_{$extension}\"; found " . self::show($name) . '.');
        }

        if (self::LICENSE !== ($manifest['license'] ?? null)) {
            $add('license', 'License must be ' . self::show(self::LICENSE) . '; found ' . self::show($manifest['license'] ?? null) . '.');
        }

        foreach (['LICENSE-MIT', 'LICENSE-APACHE'] as $licenseFile) {
            if (!self::identical("{$directory}/{$licenseFile}", "{$this->root}/{$licenseFile}")) {
                $add('files', "{$licenseFile} must be identical to the root copy.");
            }
        }

        $packageAlias = self::branchAlias($manifest);

        if ($alias !== $packageAlias) {
            $add('version', 'extra.branch-alias.dev-main must be ' . self::show($alias) . ' to match the root; found ' . self::show($packageAlias) . '.');
        }

        $require = self::map($manifest['require'] ?? null);

        if (self::PHP !== ($require['php'] ?? null)) {
            $add('php', 'require.php must be "' . self::PHP . '"; found ' . self::show($require['php'] ?? null) . '.');
        }

        foreach (array_keys($require) as $dependency) {
            if (1 !== preg_match('/^(php|ext-[a-z0-9_]+)$/', (string) $dependency)) {
                $add('dependencies', "\"{$dependency}\" is not allowed; an extension may require only php and ext-* packages.");
            }
        }

        if (array_key_exists('autoload', $manifest)) {
            $add('autoload', 'An extension holds no PHP code; remove "autoload".');
        }

        if (!is_file("{$directory}/config.m4")) {
            $add('files', 'config.m4 is missing.');
        }

        if (!is_file("{$directory}/README.md")) {
            $add('files', 'README.md is missing.');
        } elseif (!in_array('Installation', Markdown::headings((string) file_get_contents("{$directory}/README.md"), 2), true)) {
            $add('readme', 'README.md is missing a "## Installation" section.');
        }

        if ([] === glob("{$directory}/tests/*.phpt")) {
            $add('files', 'tests/ holds no *.phpt test.');
        }

        foreach (self::directories("{$directory}/vendor/*") as $library) {
            if (!is_file("{$library}/VERSION")) {
                $add('vendor', 'vendor/' . basename($library) . ' has no VERSION file; record the version and checksum of what was copied.');
            }
        }

        $constant = 'PHP_PSR_' . strtoupper(str_replace('-', '_', $extension)) . '_VERSION';
        $header = "php_psr_{$extension}.h";
        $expected = self::show($alias);

        if (!is_file("{$directory}/{$header}")) {
            $add('header', "{$header} is missing; it must define {$constant} as {$expected}.");
        } elseif (1 !== preg_match('/^#define\s+' . $constant . '\s+"([^"]*)"/m', (string) file_get_contents("{$directory}/{$header}"), $matches)) {
            $add('header', "{$header} must define {$constant} as {$expected}.");
        } elseif ($alias !== $matches[1]) {
            $add('header', "{$constant} in {$header} must be {$expected} to match the root; found " . self::show($matches[1]) . '.');
        }

        foreach ($required as $metapackage => $dependencies) {
            if (in_array("psr-components/ext-{$extension}", $dependencies, true)) {
                $add('all', "\"{$metapackage}\" must not require \"psr-components/ext-{$extension}\"; install an extension with PIE.");
            }
        }

        if (array_key_exists("ext-{$extension}", $matrix) && "extensions/{$extension}" !== $matrix["ext-{$extension}"]) {
            $add('split', "The split matrix entry for \"ext-{$extension}\" in " . self::CI . " must carry \"path: extensions/{$extension}\"; found " . (null === $matrix["ext-{$extension}"] ? 'none' : self::show($matrix["ext-{$extension}"])) . '.');
        }

        return $found;
    }

    /**
     * @param array<array-key, mixed> $manifest
     * @param array<array-key, mixed> $rootManifest
     * @param list<string> $packages
     * @param array<string, list<string>> $namespaces
     * @param list<string> $metapackages
     * @param list<string> $published
     *
     * @return list<Violation>
     */
    private function checkPackage(string $package, array $manifest, array $rootManifest, ?string $alias, array $packages, array $namespaces, array $metapackages, array $published): array
    {
        $directory = "{$this->root}/packages/{$package}";
        $metapackage = in_array($package, $metapackages, true);
        $found = [];
        $add = static function (string $rule, string $message) use (&$found, $package): void {
            $found[] = new Violation($package, $rule, $message);
        };

        if ("psr-components/{$package}" !== ($manifest['name'] ?? null)) {
            $add('name', "Package name must be \"psr-components/{$package}\"; found " . self::show($manifest['name'] ?? null) . '.');
        }

        if (self::LICENSE !== ($manifest['license'] ?? null)) {
            $add('license', 'License must be ' . self::show(self::LICENSE) . '; found ' . self::show($manifest['license'] ?? null) . '.');
        }

        $require = self::map($manifest['require'] ?? null);

        if (self::PHP !== ($require['php'] ?? null)) {
            $add('php', 'require.php must be "' . self::PHP . '"; found ' . self::show($require['php'] ?? null) . '.');
        }

        foreach (array_keys($require) as $dependency) {
            $dependency = (string) $dependency;

            if (1 !== preg_match(self::DEPENDENCY, $dependency)) {
                $add('dependencies', "\"{$dependency}\" is not allowed; packages may require only php, ext-*, psr/* and psr-components/* packages.");
            }
        }

        foreach (array_keys($require) as $dependency) {
            $constraint = self::string($require[$dependency]);
            $dependency = (string) $dependency;

            if (!str_starts_with($dependency, 'psr-components/')) {
                continue;
            }

            if (!in_array(substr($dependency, strlen('psr-components/')), $packages, true)) {
                $add('sibling', "\"{$dependency}\" is not a package in this repository.");

                continue;
            }

            $expected = self::siblingConstraint($alias, $metapackage);

            if ($expected !== $constraint) {
                $add('sibling', "\"{$dependency}\" must be required as " . self::show($expected) . '; found ' . self::show($constraint) . '.');
            }
        }

        $packageAlias = self::branchAlias($manifest);

        if ($alias !== $packageAlias) {
            $add('version', 'extra.branch-alias.dev-main must be ' . self::show($alias) . ' to match the root; found ' . self::show($packageAlias) . '.');
        }

        $psr4 = self::psr4($manifest);

        if ($metapackage) {
            if (array_key_exists('autoload', $manifest)) {
                $add('metapackage', 'A metapackage holds no code; remove "autoload".');
            }

            if (is_dir("{$directory}/src")) {
                $add('metapackage', 'A metapackage holds no code; remove src/.');
            }

            $missing = array_filter(
                $published,
                static fn(string $other): bool => !in_array($other, $metapackages, true) && !array_key_exists("psr-components/{$other}", $require),
            );

            sort($missing);

            if ([] !== $missing) {
                $add('metapackage', 'A metapackage must require every package in the split matrix of ' . self::CI . '; missing ' . implode(', ', array_map(static fn(string $other): string => "\"psr-components/{$other}\"", $missing)) . '.');
            }

            foreach (array_keys($require) as $dependency) {
                $sibling = substr((string) $dependency, strlen('psr-components/'));

                if (str_starts_with((string) $dependency, 'psr-components/') && in_array($sibling, $packages, true) && !in_array($sibling, $published, true)) {
                    $add('metapackage', "A metapackage may require only published packages; \"{$dependency}\" has no entry in the split matrix of " . self::CI . '.');
                }
            }
        } elseif (1 !== count($psr4)) {
            $add('autoload', 'autoload.psr-4 must have exactly one entry; found ' . count($psr4) . '.');
        } else {
            $namespace = (string) array_key_first($psr4);
            $path = $psr4[$namespace];

            if (!str_starts_with($namespace, 'PsrComponents\\')) {
                $add('autoload', 'The PSR-4 namespace must start with "PsrComponents\\"; found "' . $namespace . '".');
            } elseif ('src/' !== $path) {
                $add('autoload', "PSR-4 namespace \"{$namespace}\" must map to \"src/\"; found " . self::show($path) . '.');
            }

            foreach ($namespaces[$namespace] ?? [] as $other) {
                if ($other !== $package) {
                    $add('autoload', "PSR-4 namespace \"{$namespace}\" is also used by \"{$other}\".");
                }
            }
        }

        if (!is_file("{$directory}/README.md")) {
            $add('files', 'README.md is missing.');
        }

        foreach (['LICENSE-MIT', 'LICENSE-APACHE'] as $licenseFile) {
            if (!self::identical("{$directory}/{$licenseFile}", "{$this->root}/{$licenseFile}")) {
                $add('files', "{$licenseFile} must be identical to the root copy.");
            }
        }

        if (!self::identical("{$directory}/" . self::WORKFLOW, "{$this->root}/" . self::TEMPLATE)) {
            $add('files', self::WORKFLOW . ' must be identical to ' . self::TEMPLATE . '.');
        }

        $phpunit = is_file("{$this->root}/phpunit.xml.dist") ? (string) file_get_contents("{$this->root}/phpunit.xml.dist") : '';

        if (!$metapackage && !str_contains($phpunit, "<directory>packages/{$package}/tests</directory>")) {
            $add('testsuite', "phpunit.xml.dist has no <directory>packages/{$package}/tests</directory> entry.");
        }

        $requireDev = self::map($rootManifest['require-dev'] ?? null);

        if ('@dev' !== ($requireDev["psr-components/{$package}"] ?? null)) {
            $add('root', "Root composer.json require-dev must contain \"psr-components/{$package}\": \"@dev\".");
        }

        if (is_file("{$directory}/README.md")) {
            $readme = (string) file_get_contents("{$directory}/README.md");

            foreach ([...self::sectionProblems($readme, $directory), ...self::errorsProblems($readme, $directory)] as $message) {
                $add('readme', $message);
            }
        }

        if (is_dir("{$directory}/src")) {
            foreach (self::unmarkedInternals($directory) as $message) {
                $add('internal', $message);
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private static function unmarkedInternals(string $directory): array
    {
        $parser = new ParserFactory()->createForNewestSupportedVersion();
        $paths = [];

        /** @var iterable<SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$directory}/src", FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ('php' === $file->getExtension()) {
                $paths[] = $file->getPathname();
            }
        }

        sort($paths);
        $problems = [];

        foreach ($paths as $path) {
            foreach ($parser->parse((string) file_get_contents($path), new Collecting()) ?? [] as $namespace) {
                if (!$namespace instanceof Namespace_ || !in_array('Internal', $namespace->name?->getParts() ?? [], true)) {
                    continue;
                }

                foreach ($namespace->stmts as $type) {
                    if ($type instanceof ClassLike && !str_contains((string) $type->getDocComment()?->getText(), '@internal')) {
                        $problems[] = substr($path, strlen($directory) + 1) . " declares {$type->name?->toString()} without @internal.";
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function sectionProblems(string $readme, string $directory): array
    {
        $problems = [];
        $seen = [];
        $furthest = null;

        foreach (Markdown::headings($readme, 2) as $heading) {
            $rank = array_search($heading, self::SECTIONS, true);

            if (false === $rank) {
                $problems[] = "README.md has a \"## {$heading}\" section; the only sections allowed are " . implode(', ', self::SECTIONS) . '.';
            } elseif (in_array($heading, $seen, true)) {
                $problems[] = "README.md has more than one \"## {$heading}\" section.";
            } elseif (null !== $furthest && $rank < array_search($furthest, self::SECTIONS, true)) {
                $problems[] = "README.md has \"## {$heading}\" after \"## {$furthest}\"; sections must follow the order " . implode(', ', self::SECTIONS) . '.';
                $seen[] = $heading;
            } else {
                $seen[] = $heading;
                $furthest = $heading;
            }
        }

        foreach (self::REQUIRED_SECTIONS as $section => $source) {
            $required = null === $source || is_dir("{$directory}/{$source}");

            if ($required && !in_array($section, $seen, true)) {
                $problems[] = "README.md is missing a \"## {$section}\" section.";
            } elseif (!$required && !in_array($section, self::OPTIONAL_SECTIONS, true) && in_array($section, $seen, true)) {
                $problems[] = "README.md has a \"## {$section}\" section, but the package has no {$source}/.";
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function errorsProblems(string $readme, string $directory): array
    {
        if (!is_dir("{$directory}/src/Exceptions") || !in_array('Errors', Markdown::headings($readme, 2), true)) {
            return [];
        }

        $rows = self::errorsTable($readme);

        if (self::ERRORS_COLUMNS !== ($rows[0] ?? null)) {
            return ['README.md\'s "## Errors" section must start its table with the columns ' . implode(' | ', self::ERRORS_COLUMNS) . '.'];
        }

        $named = implode("\n", array_map(static fn(array $row): string => $row[0], array_slice($rows, 1)));
        $problems = [];

        foreach (self::exceptions("{$directory}/src/Exceptions") as $exception) {
            if (1 !== preg_match('/(?<![\w\\\\])' . preg_quote($exception, '/') . '(?!\w)/', $named)) {
                $problems[] = "README.md's \"## Errors\" table does not name {$exception}.";
            }
        }

        return $problems;
    }

    /**
     * @return list<list<string>>
     */
    private static function errorsTable(string $readme): array
    {
        $inErrors = false;
        $rows = [];

        foreach (Markdown::lines($readme) as $line) {
            if (1 === preg_match('/^ {0,3}##[ \t]+(.+?)[ \t]*$/', $line, $matches)) {
                $inErrors = 'Errors' === $matches[1] && [] === $rows;

                continue;
            }

            if ($inErrors && str_starts_with(ltrim($line), '|')) {
                $cells = array_map(trim(...), explode('|', trim(trim($line), '|')));

                if (1 !== preg_match('/^[\s|:-]+$/', $line)) {
                    $rows[] = $cells;
                }

                continue;
            }

            if ([] !== $rows) {
                break;
            }
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private static function exceptions(string $directory): array
    {
        $names = [];

        /** @var iterable<SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ('php' === $file->getExtension()) {
                $names[] = $file->getBasename('.php');
            }
        }

        sort($names);

        return $names;
    }

    /**
     * @return array<string, string|null>
     */
    private function matrix(): array
    {
        $ci = is_file("{$this->root}/" . self::CI) ? (string) file_get_contents("{$this->root}/" . self::CI) : '';
        $entries = [];
        $current = null;

        foreach (explode("\n", $ci) as $line) {
            if (1 === preg_match('/^\s*-\s*package:\s*([a-z0-9-]+)\s*$/', $line, $matches)) {
                $current = $matches[1];
                $entries[$current] = null;
            } elseif (null !== $current && 1 === preg_match('/^\s+path:\s*(\S+)\s*$/', $line, $matches)) {
                $entries[$current] = $matches[1];
            } elseif (1 === preg_match('/^\s*-\s/', $line)) {
                $current = null;
            }
        }

        return $entries;
    }

    /**
     * @return list<string>
     */
    private function extensions(): array
    {
        $extensions = [];

        foreach (self::directories($this->root . '/extensions/*') as $directory) {
            $extensions[] = basename($directory);
        }

        sort($extensions);

        return $extensions;
    }

    /**
     * @return list<string>
     */
    private function packages(): array
    {
        $packages = [];

        $directories = glob($this->root . '/packages/*', GLOB_ONLYDIR);

        foreach (false === $directories ? [] : $directories as $directory) {
            $packages[] = basename($directory);
        }

        sort($packages);

        return $packages;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function decode(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }

        try {
            return self::arrayOrNull(json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function arrayOrNull(mixed $value): ?array
    {
        return is_array($value) ? $value : null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * @param array<array-key, mixed> $manifest
     */
    private static function branchAlias(array $manifest): ?string
    {
        return self::string(self::map(self::map($manifest['extra'] ?? null)['branch-alias'] ?? null)['dev-main'] ?? null);
    }

    /**
     * @param array<array-key, mixed> $manifest
     *
     * @return array<array-key, string|null>
     */
    private static function psr4(array $manifest): array
    {
        return array_map(self::string(...), self::map(self::map($manifest['autoload'] ?? null)['psr-4'] ?? null));
    }

    private static function siblingConstraint(?string $alias, bool $metapackage): ?string
    {
        if (null === $alias || 1 !== preg_match('/^(\d+\.\d+)\.x-dev$/', $alias, $matches)) {
            return null;
        }

        return $metapackage ? "~{$matches[1]}.0" : '^' . $matches[1];
    }

    /**
     * @return list<string>
     */
    private static function directories(string $pattern): array
    {
        $directories = glob($pattern, GLOB_ONLYDIR);

        return false === $directories ? [] : $directories;
    }

    private static function identical(string $path, string $reference): bool
    {
        return is_file($path) && is_file($reference) && file_get_contents($path) === file_get_contents($reference);
    }

    private static function show(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
