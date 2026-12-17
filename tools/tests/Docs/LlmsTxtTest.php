<?php

declare(strict_types=1);

use PsrComponents\Tools\Docs\LlmsTxt;

function llmsFixture(?Closure $change = null): string
{
    $source = __DIR__ . '/../Fixtures/valid';
    $root = sys_get_temp_dir() . '/psr-components-llms-' . bin2hex(random_bytes(6));
    $GLOBALS['psr-components-llms'][] = $root;
    mkdir($root . '/packages/widget', recursive: true);
    copy($source . '/README.md', $root . '/README.md');

    foreach (['README.md', 'composer.json'] as $file) {
        copy($source . '/packages/widget/' . $file, $root . '/packages/widget/' . $file);
    }

    if ($change instanceof Closure) {
        $change($root);
    }

    return $root;
}

afterEach(function (): void {
    foreach ($GLOBALS['psr-components-llms'] ?? [] as $root) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($root);
    }

    $GLOBALS['psr-components-llms'] = [];
});

it('writes an llms.txt index in the llmstxt.org format', function (): void {
    expect(new LlmsTxt(llmsFixture())->index())->toBe(implode("\n", [
        '# psr-components',
        '',
        '> Widgets, strictly typed.',
        '',
        'The fixture suite exists to exercise the tools.',
        '',
        '## Packages',
        '',
        '- [psr-components/widget](https://raw.githubusercontent.com/psr-components/psr-components/main/packages/widget/README.md): Widgets that exist to exercise the validator.',
        '',
        '## Optional',
        '',
        '- [Contributing](https://raw.githubusercontent.com/psr-components/psr-components/main/CONTRIBUTING.md): How to set up the monorepo, the rules every package follows, and how releases work.',
        '- [Changelog](https://raw.githubusercontent.com/psr-components/psr-components/main/CHANGELOG.md): Every release of every package, newest first.',
        '',
    ]));
});

it('sorts packages and leaves out a missing description', function (): void {
    $root = llmsFixture(function (string $root): void {
        mkdir($root . '/packages/alpha');
        file_put_contents($root . '/packages/alpha/README.md', "# psr-components/alpha\n");
        file_put_contents($root . '/packages/alpha/composer.json', '{"name": "psr-components/alpha"}');
        mkdir($root . '/packages/no-readme');
    });
    $llms = new LlmsTxt($root);

    expect($llms->index())->toContain(
        "- [psr-components/alpha](https://raw.githubusercontent.com/psr-components/psr-components/main/packages/alpha/README.md)\n- [psr-components/widget]",
    )
        ->and($llms->index())->not->toContain('no-readme')
        ->and(strpos($llms->full(), '## psr-components/alpha'))->toBeLessThan(strpos($llms->full(), '## psr-components/widget'));
});

it('writes every package README into llms-full.txt', function (): void {
    $full = new LlmsTxt(llmsFixture())->full();

    expect($full)->toStartWith("# psr-components\n\n> Widgets, strictly typed.\n\n## psr-components/widget\n\nWidgets that exist")
        ->and($full)->toContain("### Installation\n")
        ->and($full)->toContain("```bash\n# install it\n")
        ->and($full)->toContain("###### Deepest\n")
        ->and($full)->toContain('[licence](https://github.com/psr-components/psr-components/blob/main/packages/widget/LICENSE-MIT)')
        ->and($full)->toContain('[quickstart](#quickstart)')
        ->and($full)->toContain('[the web](https://example.com)')
        ->and($full)->toContain('`$sizes[0](LICENSE-MIT)`')
        ->and($full)->toEndWith("Nothing deeper.\n")
        ->and($full)->not->toEndWith("\n\n");
});

it('rewrites relative reference definitions in llms-full.txt', function (): void {
    $root = llmsFixture(fn(string $root) => file_put_contents(
        $root . '/packages/widget/README.md',
        "\nSee the [guide][guide][^1].\n\n[guide]: ./docs/guide.md \"Guide\"\n[site]: https://example.com\n[^1]: A footnote.\n",
        FILE_APPEND,
    ));

    expect(new LlmsTxt($root)->full())
        ->toContain('[guide]: https://github.com/psr-components/psr-components/blob/main/packages/widget/docs/guide.md "Guide"')
        ->toContain('[site]: https://example.com')
        ->toContain('[^1]: A footnote.');
});

it('ends the index with exactly one newline', function (): void {
    expect(new LlmsTxt(llmsFixture())->index())->toEndWith(".\n")->not->toEndWith("\n\n");
});

it('keeps the committed llms.txt and llms-full.txt current', function (): void {
    $root = dirname(__DIR__, 3);
    $llms = new LlmsTxt($root);

    expect((string) file_get_contents($root . '/llms.txt'))->toBe($llms->index())
        ->and((string) file_get_contents($root . '/llms-full.txt'))->toBe($llms->full());
});
