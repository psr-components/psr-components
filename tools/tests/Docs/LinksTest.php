<?php

declare(strict_types=1);

use PsrComponents\Tools\Docs\Link;
use PsrComponents\Tools\Docs\Links;

function linkFixture(): Links
{
    return new Links(__DIR__ . '/../Fixtures/links');
}

it('lists the Markdown files it checks', function (): void {
    expect(linkFixture()->files())->toBe([
        'AGENTS.md',
        'CONTRIBUTING.md',
        'README.md',
        'SECURITY.md',
        'UPGRADE.md',
        'VERSIONING.md',
        'docs/benchmarks.md',
        'packages/widget/README.md',
        'packages/widget/docs/guide.md',
    ]);
});

it('extracts inline, image and reference links outside code', function (): void {
    expect(linkFixture()->in('README.md'))->toEqual([
        new Link('README.md', 3, 'CONTRIBUTING.md'),
        new Link('README.md', 3, 'CONTRIBUTING.md#getting-set-up'),
        new Link('README.md', 5, 'CONTRIBUTING.md#set-up'),
        new Link('README.md', 5, '#fixture-notes'),
        new Link('README.md', 5, 'LICENSE-MIT'),
        new Link('README.md', 16, 'https://example.com/page'),
        new Link('README.md', 16, 'CONTRIBUTING.md'),
        new Link('README.md', 18, 'CONTRIBUTING.md#getting-set-up'),
    ]);
});

it('reports missing files, missing anchors and links that leave a package', function (): void {
    expect(linkFixture()->check())->toBe([
        'README.md:5: "CONTRIBUTING.md#set-up" has no heading with that anchor.',
        'UPGRADE.md:3: "CONTRIBUTING.md#rules" has no heading with that anchor.',
        'docs/benchmarks.md:3: "missing.md" does not exist.',
        'packages/widget/README.md:3: "docs/missing.md" does not exist.',
        'packages/widget/README.md:5: "../../CONTRIBUTING.md" leaves the package, so it breaks in the split repository. Use https://github.com/psr-components/psr-components/blob/main/CONTRIBUTING.md instead.',
        'packages/widget/docs/guide.md:3: "../../../CONTRIBUTING.md" leaves the package, so it breaks in the split repository. Use https://github.com/psr-components/psr-components/blob/main/CONTRIBUTING.md instead.',
    ]);
});

function linkRoot(array $files): string
{
    $root = sys_get_temp_dir() . '/psr-components-links-' . bin2hex(random_bytes(6));
    $GLOBALS['psr-components-links'][] = $root;

    foreach ($files as $name => $content) {
        if (!is_dir(dirname($root . '/' . $name))) {
            mkdir(dirname($root . '/' . $name), recursive: true);
        }

        file_put_contents($root . '/' . $name, $content);
    }

    return $root;
}

afterEach(function (): void {
    foreach ($GLOBALS['psr-components-links'] ?? [] as $root) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($root);
    }

    $GLOBALS['psr-components-links'] = [];
});

it('keeps the anchor in the suggested URL for a link that leaves a package', function (): string {
    $root = linkRoot(['packages/gadget/README.md' => "[Rules](../../CONTRIBUTING.md#rules)\n"]);

    expect(new Links($root)->check())->toBe([
        'packages/gadget/README.md:1: "../../CONTRIBUTING.md#rules" leaves the package, so it breaks in the split repository. Use https://github.com/psr-components/psr-components/blob/main/CONTRIBUTING.md#rules instead.',
    ]);

    return $root;
});

it('removes link fixtures after each test', function (string $root): void {
    expect(is_dir($root))->toBeFalse();
})->depends('it keeps the anchor in the suggested URL for a link that leaves a package');

it('resolves dot segments and rejects paths above the root', function (): void {
    $root = linkRoot([
        'CONTRIBUTING.md' => "# Contributing\n",
        'README.md' => "[Here](./CONTRIBUTING.md) and [outside](../outside.md)\n",
    ]);

    expect(new Links($root)->check())->toBe(['README.md:1: "../outside.md" does not exist.']);
});

it('checks the target of a badge as well as its image', function (): void {
    $root = linkRoot([
        'LICENSE-MIT' => "MIT\n",
        'packages/gadget/README.md' => "[![Licence](https://img.shields.io/a.svg)](../../LICENSE-MIT) [![Docs](https://img.shields.io/b.svg)](docs/missing.md)\n",
    ]);
    $links = new Links($root);

    expect(array_map(fn($link): string => $link->target, $links->in('packages/gadget/README.md')))
        ->toBe(['https://img.shields.io/a.svg', '../../LICENSE-MIT', 'https://img.shields.io/b.svg', 'docs/missing.md'])
        ->and($links->check())->toBe([
            'packages/gadget/README.md:1: "../../LICENSE-MIT" leaves the package, so it breaks in the split repository. Use https://github.com/psr-components/psr-components/blob/main/LICENSE-MIT instead.',
            'packages/gadget/README.md:1: "docs/missing.md" does not exist.',
        ]);
});

it('ignores code fences inside list items and blockquotes', function (): void {
    $root = linkRoot(['README.md' => implode("\n", [
        '1. Dispatch the request:',
        '',
        '    ```php',
        '    $handlers[0]($request);',
        '    ```',
        '',
        '> ```php',
        '> $handlers[1]($request);',
        '> ```',
        '',
    ])]);

    expect(new Links($root)->check())->toBe([]);
});

it('skips footnote definitions', function (): void {
    $root = linkRoot(['README.md' => "Measured in seconds[^1].\n\n[^1]: See the PSR-20 text.\n"]);

    expect(new Links($root)->in('README.md'))->toBe([])
        ->and(new Links($root)->check())->toBe([]);
});

it('checks extension READMEs and reports links that leave an extension', function (): void {
    $root = linkRoot([
        'SECURITY.md' => "# Security\n",
        'extensions/gadget/README.md' => "[Policy](../../SECURITY.md#security) and [tests](tests/missing.phpt)\n",
        'extensions/gadget/notes.md' => "[Missing](missing.md)\n",
    ]);
    $links = new Links($root);

    expect($links->files())->toBe(['SECURITY.md', 'extensions/gadget/README.md'])
        ->and($links->check())->toBe([
            'extensions/gadget/README.md:1: "../../SECURITY.md#security" leaves the package, so it breaks in the split repository. Use https://github.com/psr-components/psr-components/blob/main/SECURITY.md#security instead.',
            'extensions/gadget/README.md:1: "tests/missing.phpt" does not exist.',
        ]);
});

it('reports a package link above the repository root as missing', function (): void {
    $root = linkRoot(['packages/gadget/README.md' => "[Outside](../../../outside.md)\n"]);

    expect(new Links($root)->check())->toBe(['packages/gadget/README.md:1: "../../../outside.md" does not exist.']);
});

it('keeps balanced parentheses in a link target', function (): void {
    $root = linkRoot(['README.md' => "[Clock](https://en.wikipedia.org/wiki/Clock_(disambiguation)) and [setup](CONTRIBUTING.md).\n"]);

    expect(array_map(fn($link): string => $link->target, new Links($root)->in('README.md')))
        ->toBe(['https://en.wikipedia.org/wiki/Clock_(disambiguation)', 'CONTRIBUTING.md']);
});

it('finds no broken links in the real repository', function (): void {
    expect(new Links(dirname(__DIR__, 3))->check())->toBe([]);
});
