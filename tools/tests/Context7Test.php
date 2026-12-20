<?php

declare(strict_types=1);

const CONTEXT7_KEYS = ['$schema', 'projectTitle', 'description', 'branch', 'folders', 'excludeFolders', 'excludeFiles', 'includeExtensions', 'rules', 'disallow', 'redirect', 'previousVersions', 'url', 'public_key'];

/**
 * @return list<string>
 */
function context7Problems(string $root): array
{
    try {
        $config = json_decode((string) file_get_contents($root . '/context7.json'), true, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        return ["context7.json is not valid JSON: {$exception->getMessage()}."];
    }

    if (!is_array($config)) {
        return ['context7.json must hold an object.'];
    }

    $problems = [];
    $length = static fn(mixed $value, int $min, int $max): bool => is_string($value) && mb_strlen($value) >= $min && mb_strlen($value) <= $max;
    $ignored = file($root . '/.gitignore', FILE_IGNORE_NEW_LINES) ?: [];

    foreach (array_diff(array_keys($config), CONTEXT7_KEYS) as $key) {
        $problems[] = "\"{$key}\" is not a context7.json key.";
    }

    if (!$length($config['projectTitle'] ?? null, 1, 100)) {
        $problems[] = 'projectTitle must be 1 to 100 characters.';
    }

    if (!$length($config['description'] ?? null, 10, 500)) {
        $problems[] = 'description must be 10 to 500 characters.';
    }

    foreach (['folders' => 50, 'excludeFolders' => 50, 'excludeFiles' => 100, 'rules' => 50] as $key => $max) {
        $list = $config[$key] ?? [];

        if (!is_array($list) || !array_is_list($list) || count($list) > $max || count($list) !== count(array_unique($list, SORT_REGULAR))) {
            $problems[] = "{$key} must be a list of at most {$max} unique entries.";

            continue;
        }

        foreach ($list as $entry) {
            $entry = is_string($entry) ? $entry : '';

            if (!$length($entry, 1, 255)) {
                $problems[] = "Each {$key} entry must be 1 to 255 characters.";
            } elseif ('excludeFiles' === $key && str_contains($entry, '/')) {
                $problems[] = "excludeFiles takes file names, not paths: \"{$entry}\".";
            } elseif (in_array($key, ['folders', 'excludeFolders'], true) && !is_dir("{$root}/{$entry}") && !in_array("/{$entry}", $ignored, true)) {
                $problems[] = "{$key} names \"{$entry}\", which does not exist.";
            }
        }
    }

    $excluded = is_array($config['excludeFolders'] ?? null) ? $config['excludeFolders'] : [];

    foreach (glob($root . '/packages/*/tests', GLOB_ONLYDIR) ?: [] as $tests) {
        $tests = substr($tests, strlen($root) + 1);

        if (!in_array($tests, $excluded, true)) {
            $problems[] = "excludeFolders must list \"{$tests}\".";
        }
    }

    return $problems;
}

function context7Root(string $config): string
{
    $root = sys_get_temp_dir() . '/psr-components-context7-' . bin2hex(random_bytes(6));
    mkdir($root . '/packages/widget/tests', recursive: true);
    file_put_contents($root . '/.gitignore', "/docs/private\n");
    file_put_contents($root . '/context7.json', $config);
    $GLOBALS['psr-components-context7'][] = $root;

    return $root;
}

afterEach(function (): void {
    foreach ($GLOBALS['psr-components-context7'] ?? [] as $root) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($root);
    }

    $GLOBALS['psr-components-context7'] = [];
});

it('keeps context7.json within the Context7 schema', function (): void {
    expect(context7Problems(dirname(__DIR__, 2)))->toBe([]);
});

it('accepts a git-ignored folder in excludeFolders', function (): void {
    $root = context7Root('{"projectTitle": "widget", "description": "Widgets for tests.", "folders": ["packages"], "excludeFolders": ["packages/widget/tests", "docs/private"]}');

    expect(context7Problems($root))->toBe([]);
});

it('reports what breaks the Context7 schema', function (): void {
    $root = context7Root(json_encode([
        'projectTitle' => '',
        'description' => 'Short',
        'homepage' => 'https://example.com',
        'folders' => ['packages', 'missing'],
        'excludeFolders' => 'packages/widget/tests',
        'excludeFiles' => ['docs/benchmarks.md', ''],
        'rules' => [str_repeat('x', 256)],
    ], JSON_THROW_ON_ERROR));

    expect(context7Problems($root))->toBe([
        '"homepage" is not a context7.json key.',
        'projectTitle must be 1 to 100 characters.',
        'description must be 10 to 500 characters.',
        'folders names "missing", which does not exist.',
        'excludeFolders must be a list of at most 50 unique entries.',
        'excludeFiles takes file names, not paths: "docs/benchmarks.md".',
        'Each excludeFiles entry must be 1 to 255 characters.',
        'Each rules entry must be 1 to 255 characters.',
        'excludeFolders must list "packages/widget/tests".',
    ]);
});

it('reports a context7.json that is not valid JSON', function (): void {
    expect(context7Problems(context7Root('{')))
        ->toHaveCount(1)
        ->{0}->toStartWith('context7.json is not valid JSON: Syntax error');
});

it('reports a context7.json that is not a JSON object', function (): void {
    expect(context7Problems(context7Root('"psr-components"')))->toBe(['context7.json must hold an object.']);
});
