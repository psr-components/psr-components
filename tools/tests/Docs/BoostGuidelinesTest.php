<?php

declare(strict_types=1);

use PsrComponents\Tools\Docs\BoostGuidelines;

/**
 * @param array<string, string> $files
 */
function boostRoot(array $files): string
{
    $root = sys_get_temp_dir() . '/psr-components-boost-' . bin2hex(random_bytes(6));
    $GLOBALS['psr-components-boost'][] = $root;

    foreach ($files as $name => $content) {
        if (!is_dir(dirname($root . '/' . $name))) {
            mkdir(dirname($root . '/' . $name), recursive: true);
        }

        file_put_contents($root . '/' . $name, $content);
    }

    return $root;
}

afterEach(function (): void {
    foreach ($GLOBALS['psr-components-boost'] ?? [] as $root) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($root);
    }

    $GLOBALS['psr-components-boost'] = [];
});

const WIDGET_README = <<<'MD'
    # psr-components/widget

    PSR-20 widgets for PHP 8.5. `Widget` resizes, see [the guide](docs/guide.md). It is faster than gadgets ([benchmarks](https://example.com/benchmarks.md)).

    Ignored second paragraph.

    ## Installation

    ```bash
    composer require psr-components/widget
    ```

    ## Quickstart

    ```php
    <?php

    $widget = new Widget(size: 2);
    ```

    ## Usage

    - Read the [guide](docs/guide.md) and [the web](https://example.com).

    ### Resizing

    ```php
    // ## not a heading
    $widget = $widget->withSize(3);
    ```

    ```text
    plain
    ```

    ## Testing

    ```php
    $widget = new FakeWidget();
    ```

    ```php
    $widget->assertResized();
    ```

    ## Errors

    | Exception | Thrown when |
    | --- | --- |
    | `WidgetBroken` | the widget breaks |

    ---

    Part of psr-components.

    MD;

function widgetRoot(string $manifest = '{"description": "PSR-20 widgets for PHP 8.5.", "provide": {"psr/link-implementation": "2.0", "psr/clock-implementation": "1.0", "psr/unknown-implementation": "1.0"}, "autoload": {"psr-4": {"PsrComponents\\\\Widget\\\\": "src/"}}}'): string
{
    return boostRoot([
        'packages/widget/README.md' => WIDGET_README,
        'packages/widget/composer.json' => $manifest,
        'packages/widget/src/Widget.php' => "<?php\n\n#[NoDiscard]\n",
        'packages/widget/src/Testing/FakeWidget.php' => "<?php\n",
        'packages/widget/src/Exceptions/WidgetBroken.php' => "<?php\n",
        'packages/all/README.md' => "# psr-components/all\n",
        'packages/no-readme/src/Thing.php' => "<?php\n",
    ]);
}

it('writes a Laravel Boost guideline for each package with code', function (): void {
    $files = new BoostGuidelines(widgetRoot())->files();
    $blob = 'https://github.com/psr-components/psr-components/blob/main/packages/widget/';

    expect(array_keys($files))->toBe(['packages/widget/resources/boost/guidelines/core.blade.php'])
        ->and($files['packages/widget/resources/boost/guidelines/core.blade.php'])->toBe(implode("\n", [
            '@verbatim',
            '## psr-components/widget',
            '',
            'PSR-20 widgets for PHP 8.5. `Widget` resizes, see the guide.',
            '',
            '### Quickstart',
            '',
            '<code-snippet name="Quickstart" lang="php">',
            '$widget = new Widget(size: 2);',
            '</code-snippet>',
            '',
            '### Usage',
            '',
            "- Read the [guide]({$blob}docs/guide.md) and [the web](https://example.com).",
            '',
            '#### Resizing',
            '',
            '<code-snippet name="Resizing" lang="php">',
            '// ## not a heading',
            '$widget = $widget->withSize(3);',
            '</code-snippet>',
            '',
            '```text',
            'plain',
            '```',
            '',
            '### Testing',
            '',
            '<code-snippet name="Testing with FakeWidget" lang="php">',
            '$widget = new FakeWidget();',
            '</code-snippet>',
            '',
            '<code-snippet name="Testing" lang="php">',
            '$widget->assertResized();',
            '</code-snippet>',
            '',
            '### Best practices',
            '',
            '- Type your code against `Psr\\Clock\\ClockInterface`, `Psr\\Link\\LinkInterface` and `Psr\\Link\\LinkProviderInterface` rather than psr-components classes, so any PSR-20 implementation can replace this one.',
            '- In tests, use `PsrComponents\\Widget\\Testing\\FakeWidget` instead of a mock, and check what your code did with its `assert*()` methods.',
            '- Methods marked `#[\\NoDiscard]` return a new instance and leave the original unchanged, so always use their return value.',
            '- Catch the specific exceptions in `PsrComponents\\Widget\\Exceptions`; each message says what went wrong and what to do next.',
            '@endverbatim',
            '',
        ]));
});

it('leaves out best practices the package gives no grounds for', function (): void {
    $root = widgetRoot('{"description": "Widgets."}');
    file_put_contents($root . '/packages/widget/src/Widget.php', "<?php\n");
    unlink($root . '/packages/widget/src/Testing/FakeWidget.php');
    rmdir($root . '/packages/widget/src/Testing');
    unlink($root . '/packages/widget/src/Exceptions/WidgetBroken.php');
    rmdir($root . '/packages/widget/src/Exceptions');

    expect(new BoostGuidelines($root)->files()['packages/widget/resources/boost/guidelines/core.blade.php'])
        ->toEndWith('</code-snippet>' . "\n\n" . '<code-snippet name="Testing" lang="php">' . "\n" . '$widget->assertResized();' . "\n</code-snippet>\n@endverbatim\n");
});

it('names a single PSR interface on its own', function (): void {
    $root = widgetRoot('{"description": "PSR-3 widgets.", "provide": {"psr/log-implementation": "3.0"}}');

    expect(new BoostGuidelines($root)->files()['packages/widget/resources/boost/guidelines/core.blade.php'])
        ->toContain("\n- Type your code against `Psr\\Log\\LoggerInterface` rather than psr-components classes, so any PSR-3 implementation can replace this one.\n");
});

it('returns nothing for a repository without packages', function (): void {
    expect(new BoostGuidelines(boostRoot(['README.md' => "# Empty\n"]))->files())->toBe([]);
});

it('keeps the committed Laravel Boost guidelines current', function (): void {
    $root = dirname(__DIR__, 3);

    foreach (new BoostGuidelines($root)->files() as $path => $content) {
        expect((string) @file_get_contents($root . '/' . $path))->toBe($content, "{$path} is out of date. Run composer docs:llms.");
    }
});
