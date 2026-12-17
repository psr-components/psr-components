<?php

declare(strict_types=1);

use PsrComponents\Tools\Docs\Link;
use PsrComponents\Tools\Docs\Links;

function linkFixture(): Links
{
    return new Links(__DIR__ . '/../Fixtures/links');
}

it('lists the Markdown files it checks', function (): void {
    expect(linkFixture()->files())->toBe(['CONTRIBUTING.md', 'README.md', 'packages/widget/README.md']);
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
        'packages/widget/README.md:3: "docs/missing.md" does not exist.',
        'packages/widget/README.md:5: "../../CONTRIBUTING.md" leaves the package, so it breaks in the split repository. Use https://github.com/psr-components/psr-components/blob/main/CONTRIBUTING.md instead.',
    ]);
});

it('keeps the anchor in the suggested URL for a link that leaves a package', function (): void {
    $root = sys_get_temp_dir() . '/psr-components-links-' . bin2hex(random_bytes(6));
    mkdir($root . '/packages/gadget', recursive: true);
    file_put_contents($root . '/packages/gadget/README.md', "[Rules](../../CONTRIBUTING.md#rules)\n");

    $problems = new Links($root)->check();

    unlink($root . '/packages/gadget/README.md');
    rmdir($root . '/packages/gadget');
    rmdir($root . '/packages');
    rmdir($root);

    expect($problems)->toBe([
        'packages/gadget/README.md:1: "../../CONTRIBUTING.md#rules" leaves the package, so it breaks in the split repository. Use https://github.com/psr-components/psr-components/blob/main/CONTRIBUTING.md#rules instead.',
    ]);
});

it('resolves dot segments and rejects paths above the root', function (): void {
    $root = sys_get_temp_dir() . '/psr-components-links-' . bin2hex(random_bytes(6));
    mkdir($root);
    file_put_contents($root . '/CONTRIBUTING.md', "# Contributing\n");
    file_put_contents($root . '/README.md', "[Here](./CONTRIBUTING.md) and [outside](../outside.md)\n");

    $problems = new Links($root)->check();

    unlink($root . '/CONTRIBUTING.md');
    unlink($root . '/README.md');
    rmdir($root);

    expect($problems)->toBe(['README.md:1: "../outside.md" does not exist.']);
});

it('finds no broken links in the real repository', function (): void {
    expect(new Links(dirname(__DIR__, 3))->check())->toBe([]);
});
