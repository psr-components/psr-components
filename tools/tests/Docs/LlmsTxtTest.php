<?php

declare(strict_types=1);

use PsrComponents\Tools\Docs\LlmsTxt;

function removeLlmsSource(string $root): void
{
    unlink($root . '/packages/widget/src/Internal/Helper.php');
    unlink($root . '/packages/widget/src/Widget.php');
    rmdir($root . '/packages/widget/src/Internal');
    rmdir($root . '/packages/widget/src');
}

function llmsFixture(?Closure $change = null): string
{
    $source = __DIR__ . '/../Fixtures/valid';
    $root = sys_get_temp_dir() . '/psr-components-llms-' . bin2hex(random_bytes(6));
    $GLOBALS['psr-components-llms'][] = $root;
    mkdir($root . '/packages/widget', recursive: true);
    copy($source . '/README.md', $root . '/README.md');

    foreach (['README.md', 'composer.json', 'src/Widget.php', 'src/Internal/Helper.php'] as $file) {
        if (!is_dir(dirname($root . '/packages/widget/' . $file))) {
            mkdir(dirname($root . '/packages/widget/' . $file), recursive: true);
        }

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
        "- [Benchmarks](https://raw.githubusercontent.com/psr-components/psr-components/main/docs/benchmarks.md): How each package's speed compares with the most widely used implementations of its PSR, and which comparisons CI gates.",
        '- [Contributing](https://raw.githubusercontent.com/psr-components/psr-components/main/CONTRIBUTING.md): How to set up the monorepo, the rules every package follows, and how releases work.',
        '- [Changelog](https://raw.githubusercontent.com/psr-components/psr-components/main/CHANGELOG.md): Every release of every package, newest first.',
        '',
    ]));
});

it('leaves badges under the title out of the summary', function (): void {
    $root = llmsFixture(fn(string $root) => file_put_contents($root . '/README.md', str_replace(
        "# psr-components\n\n",
        "# psr-components\n\n[![Coverage](https://example.com/coverage.svg)](https://example.com/report)\n![Build](https://example.com/build.svg)\n\n",
        (string) file_get_contents($root . '/README.md'),
    )));

    expect(new LlmsTxt($root)->index())->toStartWith("# psr-components\n\n> Widgets, strictly typed.\n\nThe fixture suite exists to exercise the tools.\n\n## Packages\n");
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

function widgetDocs(string $root): void
{
    mkdir($root . '/packages/widget/docs');
    file_put_contents($root . '/packages/widget/docs/sizing.md', implode("\n", [
        '# Sizing widgets',
        '',
        'How a widget picks its size,',
        'and how to change it.',
        '',
        'More detail.',
        '',
        '## Limits',
        '',
        'See the [readme](../README.md), the [guide](./guide.md), the [source](../src/Widget.php), [limits](#limits) and [the web](https://example.com).',
        '',
        '##### Fine print',
        '',
        '###### Finer print',
        '',
    ]));
    file_put_contents($root . '/packages/widget/docs/guide.md', "Untitled notes.\n");
}

it('lists each package docs file after its README in llms.txt', function (): void {
    $index = new LlmsTxt(llmsFixture(widgetDocs(...)))->index();

    expect($index)->toContain(implode("\n", [
        '- [psr-components/widget](https://raw.githubusercontent.com/psr-components/psr-components/main/packages/widget/README.md): Widgets that exist to exercise the validator.',
        '- [psr-components/widget: guide](https://raw.githubusercontent.com/psr-components/psr-components/main/packages/widget/docs/guide.md)',
        '- [psr-components/widget: Sizing widgets](https://raw.githubusercontent.com/psr-components/psr-components/main/packages/widget/docs/sizing.md): How a widget picks its size, and how to change it.',
        '',
    ]));
});

it('writes each package docs file and API reference after its README in llms-full.txt', function (): void {
    $full = new LlmsTxt(llmsFixture(widgetDocs(...)))->full();
    $blob = 'https://github.com/psr-components/psr-components/blob/main/packages/widget/';

    expect($full)->toContain(implode("\n", [
        'Nothing deeper.',
        '',
        'Untitled notes.',
        '',
        '### Sizing widgets',
        '',
        'How a widget picks its size,',
        'and how to change it.',
        '',
        'More detail.',
        '',
        '#### Limits',
        '',
        "See the [readme]({$blob}README.md), the [guide]({$blob}docs/guide.md), the [source]({$blob}src/Widget.php), [limits](#limits) and [the web](https://example.com).",
        '',
        '###### Fine print',
        '',
        '###### Finer print',
        '',
        '### API reference',
        '',
        'Generated from `src/`: every public type outside `Internal` namespaces, with its public constants, enum cases, properties and method signatures.',
        '',
        '```php',
        'namespace PsrComponents\Widget;',
        '',
        'final class Widget',
    ]))
        ->and($full)->not->toContain('Helper')
        ->and($full)->toEndWith("}\n```\n");
});

it('leaves out the API reference of a package without public types', function (): void {
    $root = llmsFixture(fn(string $root) => unlink($root . '/packages/widget/src/Widget.php'));

    expect(new LlmsTxt($root)->full())->not->toContain('API reference');
});

it('writes every package README into llms-full.txt', function (): void {
    $full = new LlmsTxt(llmsFixture(fn(string $root) => removeLlmsSource($root)))->full();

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
