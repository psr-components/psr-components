<?php

declare(strict_types=1);

use PsrComponents\Tools\Monorepo\Validator;
use PsrComponents\Tools\Monorepo\Violation;

function monorepoFixture(?Closure $mutate = null): string
{
    $root = sys_get_temp_dir() . '/psr-components-validator-' . bin2hex(random_bytes(6));
    $source = __DIR__ . '/../Fixtures/valid';
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );

    mkdir($root);

    foreach ($items as $item) {
        $target = $root . substr($item->getPathname(), strlen($source));
        $item->isDir() ? mkdir($target) : copy($item->getPathname(), $target);
    }

    $GLOBALS['psr-components-fixtures'][] = $root;

    if ($mutate instanceof Closure) {
        $mutate($root);
    }

    return $root;
}

function mutateJson(string $path, Closure $change): void
{
    $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    file_put_contents($path, json_encode($change($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

function addGadget(string $root, ?Closure $change = null): void
{
    $package = $root . '/packages/gadget';
    mkdir($package . '/.github/workflows', recursive: true);

    foreach (['README.md', 'LICENSE-MIT', 'LICENSE-APACHE', '.github/workflows/close-pull-request.yml', 'composer.json'] as $file) {
        copy($root . '/packages/widget/' . $file, $package . '/' . $file);
    }

    file_put_contents($package . '/README.md', str_replace([WIDGET_TESTING, WIDGET_ERRORS], '', (string) file_get_contents($package . '/README.md')));

    mutateJson($package . '/composer.json', fn(array $c): array => ($change ?? fn(array $c): array => $c)([
        ...$c,
        'name' => 'psr-components/gadget',
        'autoload' => ['psr-4' => ['PsrComponents\\Gadget\\' => 'src/']],
    ]));
    mutateJson($root . '/composer.json', fn(array $c): array => [
        ...$c,
        'require-dev' => [...$c['require-dev'], 'psr-components/gadget' => '@dev'],
    ]);
    file_put_contents($root . '/phpunit.xml.dist', str_replace(
        '</testsuites>',
        '<testsuite name="gadget"><directory>packages/gadget/tests</directory></testsuite></testsuites>',
        (string) file_get_contents($root . '/phpunit.xml.dist'),
    ));
}

function addBundle(string $root, string $name = 'bundle', ?Closure $change = null, bool $lean = true): void
{
    $package = $root . '/packages/' . $name;
    mkdir($package . '/.github/workflows', recursive: true);

    foreach (['README.md', 'LICENSE-MIT', 'LICENSE-APACHE', '.github/workflows/close-pull-request.yml'] as $file) {
        copy($root . '/packages/widget/' . $file, $package . '/' . $file);
    }

    if ($lean) {
        file_put_contents($package . '/README.md', str_replace([WIDGET_TESTING, WIDGET_ERRORS], '', (string) file_get_contents($package . '/README.md')));
    }

    file_put_contents($package . '/composer.json', json_encode(($change ?? fn(array $c): array => $c)([
        'name' => 'psr-components/' . $name,
        'license' => ['MIT', 'Apache-2.0'],
        'type' => 'metapackage',
        'require' => ['php' => '^8.5', 'psr-components/widget' => '~0.1.0'],
        'extra' => ['branch-alias' => ['dev-main' => '0.1.x-dev']],
    ]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    mutateJson($root . '/composer.json', fn(array $c): array => [
        ...$c,
        'require-dev' => [...$c['require-dev'], 'psr-components/' . $name => '@dev'],
    ]);
}

function publish(string $root, string $name): void
{
    file_put_contents($root . '/.github/workflows/ci.yml', "          - package: {$name}\n            key: SPLIT_KEY\n", FILE_APPEND);
}

function widgetJson(Closure $change): Closure
{
    return fn(string $root) => mutateJson($root . '/packages/widget/composer.json', $change);
}

function violations(string $root): array
{
    return array_map(strval(...), new Validator($root)->validate());
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($path);
}

afterEach(function (): void {
    foreach ($GLOBALS['psr-components-fixtures'] ?? [] as $root) {
        removeTree($root);
    }

    $GLOBALS['psr-components-fixtures'] = [];
});

it('creates fixtures in the temporary directory', function (): string {
    $root = monorepoFixture();

    expect(is_dir($root))->toBeTrue();

    return $root;
});

it('removes fixtures after each test', function (string $root): void {
    expect(is_dir($root))->toBeFalse();
})->depends('it creates fixtures in the temporary directory');

it('accepts a valid monorepo', function (): void {
    expect(new Validator(monorepoFixture())->validate())->toBe([]);
});

it('accepts a valid monorepo with a sibling dependency', function (): void {
    $root = monorepoFixture(fn(string $root) => addGadget($root, fn(array $c): array => [
        ...$c,
        'require' => [...$c['require'], 'psr-components/widget' => '^0.1'],
    ]));

    expect(violations($root))->toBe([]);
});

it('exposes violations as readonly values', function (): void {
    $violation = new Violation('widget', 'name', 'Broken.');

    expect($violation->package)->toBe('widget')
        ->and($violation->rule)->toBe('name')
        ->and($violation->message)->toBe('Broken.')
        ->and((string) $violation)->toBe('widget: [name] Broken.');
});

it('rejects a malformed composer.json and skips the other rules', function (): void {
    $root = monorepoFixture(fn(string $root) => file_put_contents($root . '/packages/widget/composer.json', '{'));

    expect(violations($root))->toBe(['widget: [json] composer.json is missing or is not valid JSON.']);
});

it('rejects a missing composer.json', function (): void {
    $root = monorepoFixture(fn(string $root) => unlink($root . '/packages/widget/composer.json'));

    expect(violations($root))->toBe(['widget: [json] composer.json is missing or is not valid JSON.']);
});

it('rejects a composer.json that is not an object', function (): void {
    $root = monorepoFixture(fn(string $root) => file_put_contents($root . '/packages/widget/composer.json', '"widget"'));

    expect(violations($root))->toBe(['widget: [json] composer.json is missing or is not valid JSON.']);
});

it('rejects a wrong package name', function (): void {
    $root = monorepoFixture(widgetJson(fn(array $c): array => [...$c, 'name' => 'acme/widget']));

    expect(violations($root))->toBe(['widget: [name] Package name must be "psr-components/widget"; found "acme/widget".']);
});

it('rejects a single licence', function (): void {
    $root = monorepoFixture(widgetJson(fn(array $c): array => [...$c, 'license' => 'MIT']));

    expect(violations($root))->toBe(['widget: [license] License must be ["MIT","Apache-2.0"]; found "MIT".']);
});

it('rejects an older PHP floor', function (): void {
    $root = monorepoFixture(widgetJson(fn(array $c): array => [...$c, 'require' => [...$c['require'], 'php' => '^8.4']]));

    expect(violations($root))->toBe(['widget: [php] require.php must be "^8.5"; found "^8.4".']);
});

it('rejects a missing PHP floor', function (): void {
    $root = monorepoFixture(widgetJson(function (array $c): array {
        unset($c['require']['php']);

        return $c;
    }));

    expect(violations($root))->toBe(['widget: [php] require.php must be "^8.5"; found null.']);
});

it('rejects a runtime dependency outside psr namespaces', function (): void {
    $root = monorepoFixture(widgetJson(fn(array $c): array => [...$c, 'require' => [...$c['require'], 'guzzlehttp/guzzle' => '^7']]));

    expect(violations($root))
        ->toBe(['widget: [dependencies] "guzzlehttp/guzzle" is not allowed; packages may require only php, ext-*, psr/* and psr-components/* packages.']);
});

it('rejects a sibling that does not exist', function (): void {
    $root = monorepoFixture(widgetJson(fn(array $c): array => [...$c, 'require' => [...$c['require'], 'psr-components/missing' => '^0.1']]));

    expect(violations($root))->toBe(['widget: [sibling] "psr-components/missing" is not a package in this repository.']);
});

it('rejects a sibling constraint outside the lockstep version', function (): void {
    $root = monorepoFixture(fn(string $root) => addGadget($root, fn(array $c): array => [
        ...$c,
        'require' => [...$c['require'], 'psr-components/widget' => '^1.0'],
    ]));

    expect(violations($root))->toBe(['gadget: [sibling] "psr-components/widget" must be required as "^0.1"; found "^1.0".']);
});

it('rejects a branch alias that differs from the root', function (): void {
    $root = monorepoFixture(widgetJson(fn(array $c): array => [...$c, 'extra' => ['branch-alias' => ['dev-main' => '0.2.x-dev']]]));

    expect(violations($root))->toBe(['widget: [version] extra.branch-alias.dev-main must be "0.1.x-dev" to match the root; found "0.2.x-dev".']);
});

it('cannot check sibling constraints without a root branch alias', function (): void {
    $root = monorepoFixture(function (string $root): void {
        addGadget($root, fn(array $c): array => [...$c, 'require' => [...$c['require'], 'psr-components/widget' => '^0.1']]);
        mutateJson($root . '/composer.json', fn(array $c): array => [...$c, 'extra' => []]);
    });

    expect(violations($root))->toBe([
        'gadget: [sibling] "psr-components/widget" must be required as null; found "^0.1".',
        'gadget: [version] extra.branch-alias.dev-main must be null to match the root; found "0.1.x-dev".',
        'widget: [version] extra.branch-alias.dev-main must be null to match the root; found "0.1.x-dev".',
    ]);
});

it('rejects more than one PSR-4 root', function (): void {
    $root = monorepoFixture(widgetJson(fn(array $c): array => [...$c, 'autoload' => ['psr-4' => [
        'PsrComponents\\Widget\\' => 'src/',
        'PsrComponents\\Extra\\' => 'extra/',
    ]]]));

    expect(violations($root))->toBe(['widget: [autoload] autoload.psr-4 must have exactly one entry; found 2.']);
});

it('rejects a namespace outside PsrComponents', function (): void {
    $root = monorepoFixture(widgetJson(fn(array $c): array => [...$c, 'autoload' => ['psr-4' => ['App\\' => 'src/']]]));

    expect(violations($root))->toBe(['widget: [autoload] The PSR-4 namespace must start with "PsrComponents\\"; found "App\\".']);
});

it('rejects a PSR-4 root that does not map to src', function (): void {
    $root = monorepoFixture(widgetJson(fn(array $c): array => [...$c, 'autoload' => ['psr-4' => ['PsrComponents\\Widget\\' => 'lib/']]]));

    expect(violations($root))->toBe(['widget: [autoload] PSR-4 namespace "PsrComponents\\Widget\\" must map to "src/"; found "lib/".']);
});

it('rejects two packages sharing a namespace', function (): void {
    $root = monorepoFixture(fn(string $root) => addGadget($root, fn(array $c): array => [
        ...$c,
        'autoload' => ['psr-4' => ['PsrComponents\\Widget\\' => 'src/']],
    ]));

    expect(violations($root))->toBe([
        'gadget: [autoload] PSR-4 namespace "PsrComponents\\Widget\\" is also used by "widget".',
        'widget: [autoload] PSR-4 namespace "PsrComponents\\Widget\\" is also used by "gadget".',
    ]);
});

it('rejects a missing README', function (): void {
    $root = monorepoFixture(fn(string $root) => unlink($root . '/packages/widget/README.md'));

    expect(violations($root))->toBe(['widget: [files] README.md is missing.']);
});

it('rejects an edited licence', function (): void {
    $root = monorepoFixture(fn(string $root) => file_put_contents($root . '/packages/widget/LICENSE-MIT', "Edited\n"));

    expect(violations($root))->toBe(['widget: [files] LICENSE-MIT must be identical to the root copy.']);
});

it('rejects an edited close-pull-request workflow', function (): void {
    $root = monorepoFixture(fn(string $root) => file_put_contents($root . '/packages/widget/.github/workflows/close-pull-request.yml', "edited\n"));

    expect(violations($root))
        ->toBe(['widget: [files] .github/workflows/close-pull-request.yml must be identical to tools/templates/close-pull-request.yml.']);
});

it('rejects a package missing from the test suites', function (): void {
    $root = monorepoFixture(fn(string $root) => file_put_contents($root . '/phpunit.xml.dist', '<phpunit/>'));

    expect(violations($root))->toBe(['widget: [testsuite] phpunit.xml.dist has no <directory>packages/widget/tests</directory> entry.']);
});

it('rejects a package missing from the root require-dev', function (): void {
    $root = monorepoFixture(fn(string $root) => mutateJson($root . '/composer.json', fn(array $c): array => [...$c, 'require-dev' => []]));

    expect(violations($root))->toBe(['widget: [root] Root composer.json require-dev must contain "psr-components/widget": "@dev".']);
});

function widgetReadme(Closure $change): Closure
{
    return function (string $root) use ($change): void {
        $path = $root . '/packages/widget/README.md';
        file_put_contents($path, $change((string) file_get_contents($path)));
    };
}

const WIDGET_ERRORS = "## Errors\n\n| Exception | Thrown when |\n| --- | --- |\n| `WidgetBroken` | the widget breaks |\n\n";

const WIDGET_TESTING = "## Testing\n\nUse `FakeWidget` in tests.\n\n";

it('does not require a Usage section', function (): void {
    $root = monorepoFixture(widgetReadme(fn(string $readme): string => preg_replace('/## Usage\n\n.*\n\n/', '', $readme)));

    expect(violations($root))->toBe([]);
});

it('rejects a README without Installation or Quickstart', function (): void {
    $root = monorepoFixture(widgetReadme(fn(string $readme): string => str_replace(['## Installation', '## Quickstart'], ['### Installation', '### Quickstart'], $readme)));

    expect(violations($root))->toBe([
        'widget: [readme] README.md is missing a "## Installation" section.',
        'widget: [readme] README.md is missing a "## Quickstart" section.',
    ]);
});

it('rejects a README without an Errors section when the package has exceptions', function (): void {
    $root = monorepoFixture(widgetReadme(fn(string $readme): string => str_replace(WIDGET_ERRORS, '', $readme)));

    expect(violations($root))->toBe(['widget: [readme] README.md is missing a "## Errors" section.']);
});

it('rejects a README without a Testing section when the package has fakes', function (): void {
    $root = monorepoFixture(widgetReadme(fn(string $readme): string => str_replace(WIDGET_TESTING, '', $readme)));

    expect(violations($root))->toBe(['widget: [readme] README.md is missing a "## Testing" section.']);
});

it('rejects an Errors section when the package has no exceptions', function (): void {
    $root = monorepoFixture(fn(string $root) => removeTree($root . '/packages/widget/src/Exceptions'));

    expect(violations($root))->toBe(['widget: [readme] README.md has a "## Errors" section, but the package has no src/Exceptions/.']);
});

it('allows a Testing section when the package has no fakes', function (): void {
    $root = monorepoFixture(fn(string $root) => removeTree($root . '/packages/widget/src/Testing'));

    expect(violations($root))->toBe([]);
});

it('accepts a README without Testing or Errors when the package has neither', function (): void {
    $root = monorepoFixture(function (string $root): void {
        removeTree($root . '/packages/widget/src/Testing');
        removeTree($root . '/packages/widget/src/Exceptions');
        widgetReadme(fn(string $readme): string => str_replace([WIDGET_TESTING, WIDGET_ERRORS], '', $readme))($root);
    });

    expect(violations($root))->toBe([]);
});

it('rejects a section outside the standard set', function (): void {
    $root = monorepoFixture(widgetReadme(fn(string $readme): string => str_replace('###### Deepest', '## Next steps', $readme)));

    expect(violations($root))->toBe([
        'widget: [readme] README.md has a "## Next steps" section; the only sections allowed are Installation, Quickstart, Usage, Testing, Errors.',
    ]);
});

it('rejects a heading that only starts with a section name', function (): void {
    $root = monorepoFixture(widgetReadme(fn(string $readme): string => str_replace('## Testing', '## Testing with widgets', $readme)));

    expect(violations($root))->toBe([
        'widget: [readme] README.md has a "## Testing with widgets" section; the only sections allowed are Installation, Quickstart, Usage, Testing, Errors.',
        'widget: [readme] README.md is missing a "## Testing" section.',
    ]);
});

it('rejects a section that appears twice', function (): void {
    $root = monorepoFixture(widgetReadme(fn(string $readme): string => $readme . "\n## Errors\n\nAgain.\n"));

    expect(violations($root))->toBe(['widget: [readme] README.md has more than one "## Errors" section.']);
});

it('rejects README sections out of order', function (): void {
    $root = monorepoFixture(widgetReadme(fn(string $readme): string => strtr($readme, ['## Installation' => '## Quickstart', '## Quickstart' => '## Installation'])));

    expect(violations($root))->toBe([
        'widget: [readme] README.md has "## Installation" after "## Quickstart"; sections must follow the order Installation, Quickstart, Usage, Testing, Errors.',
    ]);
});

it('does not count a heading inside a code fence as a section', function (): void {
    $root = monorepoFixture(widgetReadme(fn(string $readme): string => str_replace("## Testing\n", "```\n## Testing\n```\n", $readme)));

    expect(violations($root))->toBe(['widget: [readme] README.md is missing a "## Testing" section.']);
});

it('rejects an Errors section without a table', function (): void {
    $root = monorepoFixture(widgetReadme(fn(string $readme): string => str_replace(WIDGET_ERRORS, "## Errors\n\nWidgets never fail.\n\n", $readme)));

    expect(violations($root))->toBe(['widget: [readme] README.md\'s "## Errors" section must start its table with the columns Exception | Thrown when.']);
});

it('rejects an Errors table with other columns', function (): void {
    $root = monorepoFixture(widgetReadme(fn(string $readme): string => str_replace(
        "| Exception | Thrown when |\n| --- | --- |\n| `WidgetBroken` | the widget breaks |",
        "| Exception | Extends | Thrown when | Context |\n| --- | --- | --- | --- |\n| `WidgetBroken` | `RuntimeException` | the widget breaks | `WidgetBroken::\$size` |",
        $readme,
    )));

    expect(violations($root))->toBe(['widget: [readme] README.md\'s "## Errors" section must start its table with the columns Exception | Thrown when.']);
});

it('accepts an Errors table with the standard columns and loose spacing', function (): void {
    $root = monorepoFixture(widgetReadme(fn(string $readme): string => str_replace(
        "| Exception | Thrown when |\n| --- | --- |\n| `WidgetBroken` | the widget breaks |",
        "Widgets fail rarely.\n\n|Exception|  Thrown when  |\n|:---|---|\n|WidgetBroken|the widget breaks|",
        $readme,
    )));

    expect(violations($root))->toBe([]);
});

it('ignores a table in a code block inside the Errors section', function (): void {
    $root = monorepoFixture(widgetReadme(fn(string $readme): string => str_replace(
        "| Exception | Thrown when |\n| --- | --- |\n| `WidgetBroken` | the widget breaks |",
        "```text\n| Exception | Thrown when |\n```",
        $readme,
    )));

    expect(violations($root))->toBe(['widget: [readme] README.md\'s "## Errors" section must start its table with the columns Exception | Thrown when.']);
});

it('rejects an Errors table that leaves out an exception', function (): void {
    $root = monorepoFixture(function (string $root): void {
        mkdir($root . '/packages/widget/src/Exceptions/Deep');
        file_put_contents($root . '/packages/widget/src/Exceptions/Deep/WidgetLost.php', '<?php namespace PsrComponents\Widget\Exceptions\Deep; final class WidgetLost extends \RuntimeException {}');
        file_put_contents($root . '/packages/widget/src/Exceptions/notes.txt', 'Not a class.');
        widgetReadme(fn(string $readme): string => str_replace('the widget breaks |', 'the widget breaks, not WidgetLost or WidgetBrokenAgain |', $readme))($root);
    });

    expect(violations($root))->toBe(['widget: [readme] README.md\'s "## Errors" table does not name WidgetLost.']);
});

it('matches an exception by its short name in the Exception column', function (): void {
    $root = monorepoFixture(widgetReadme(fn(string $readme): string => str_replace('`WidgetBroken`', '`WidgetBrokenAgain`', $readme)));

    expect(violations($root))->toBe(['widget: [readme] README.md\'s "## Errors" table does not name WidgetBroken.']);
});

it('reads the Errors table only from the Errors section', function (): void {
    $root = monorepoFixture(widgetReadme(fn(string $readme): string => str_replace(
        "## Usage\n",
        "## Usage\n\n| Exception | Thrown when |\n| --- | --- |\n| `Other` | never |\n",
        str_replace('`WidgetBroken`', '`Other`', $readme),
    )));

    expect(violations($root))->toBe(['widget: [readme] README.md\'s "## Errors" table does not name WidgetBroken.']);
});

it('checks nothing in a README that is missing', function (): void {
    $root = monorepoFixture(fn(string $root) => unlink($root . '/packages/widget/README.md'));

    expect(violations($root))->toBe(['widget: [files] README.md is missing.']);
});

it('does not require a Quickstart in a metapackage README', function (): void {
    $root = monorepoFixture(function (string $root): void {
        addBundle($root);
        file_put_contents($root . '/packages/bundle/README.md', preg_replace('/## Quickstart\n\n```php\n.*?```\n\n/s', '', (string) file_get_contents($root . '/packages/bundle/README.md')));
    });

    expect((string) file_get_contents($root . '/packages/bundle/README.md'))->not->toContain('## Quickstart')
        ->and(violations($root))->toBe([]);
});

it('holds a metapackage README to the same sections, without Errors', function (): void {
    $root = monorepoFixture(fn(string $root) => addBundle($root, lean: false));

    expect(violations($root))->toBe(['bundle: [readme] README.md has a "## Errors" section, but the package has no src/Exceptions/.']);
});

it('rejects a class in an Internal namespace without @internal', function (): void {
    $root = monorepoFixture(function (string $root): void {
        $path = $root . '/packages/widget/src/Internal/Helper.php';
        file_put_contents($path, str_replace("/**\n * @internal\n */\n", '', (string) file_get_contents($path)));
    });

    expect(violations($root))->toBe(['widget: [internal] src/Internal/Helper.php declares Helper without @internal.']);
});

it('rejects an interface, trait or enum in a nested Internal namespace without @internal', function (): void {
    $root = monorepoFixture(function (string $root): void {
        mkdir($root . '/packages/widget/src/Testing/Internal', recursive: true);
        file_put_contents($root . '/packages/widget/src/Testing/Internal/Kinds.php', implode("\n", [
            '<?php',
            'namespace PsrComponents\Widget\Testing\Internal;',
            '/** @template T */',
            'interface Shape {}',
            '#[Attribute]',
            'trait Sized {}',
            'enum Kind {}',
            '/** @internal */',
            'final class Marked {}',
            '',
        ]));
    });

    expect(violations($root))->toBe([
        'widget: [internal] src/Testing/Internal/Kinds.php declares Shape without @internal.',
        'widget: [internal] src/Testing/Internal/Kinds.php declares Sized without @internal.',
        'widget: [internal] src/Testing/Internal/Kinds.php declares Kind without @internal.',
    ]);
});

it('does not require @internal outside an Internal namespace segment', function (): void {
    $root = monorepoFixture(function (string $root): void {
        mkdir($root . '/packages/widget/src/Internals');
        file_put_contents($root . '/packages/widget/src/Internals/Tool.php', '<?php namespace PsrComponents\Widget\Internals; final class Tool {}');
        file_put_contents($root . '/packages/widget/src/Global.php', '<?php final class GlobalTool {}');
    });

    expect(violations($root))->toBe([]);
});

it('keeps the real repository valid', function (): void {
    expect(violations(dirname(__DIR__, 3)))->toBe([]);
});

it('reports every rule a package breaks, in rule order', function (): void {
    $root = monorepoFixture(widgetJson(fn(array $c): array => [...$c, 'name' => 'acme/widget', 'license' => 'MIT']));

    expect(violations($root))->toBe([
        'widget: [name] Package name must be "psr-components/widget"; found "acme/widget".',
        'widget: [license] License must be ["MIT","Apache-2.0"]; found "MIT".',
    ]);
});

it('treats a repository without packages as valid', function (): void {
    $root = monorepoFixture(fn(string $root) => removeTree($root . '/packages/widget'));

    expect(violations($root))->toBe([]);
});

it('reports success from the command line', function (): void {
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/../../bin/monorepo', 'validate', monorepoFixture()],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $output = stream_get_contents($pipes[1]);

    expect(proc_close($process))->toBe(0)
        ->and(trim((string) $output))->toBe('All 1 packages valid.');
});

it('reports violations from the command line', function (): void {
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/../../bin/monorepo', 'validate', monorepoFixture(widgetJson(fn(array $c): array => [...$c, 'name' => 'acme/widget']))],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $output = stream_get_contents($pipes[1]);

    expect(proc_close($process))->toBe(1)
        ->and(trim((string) $output))->toBe('widget: [name] Package name must be "psr-components/widget"; found "acme/widget".');
});

it('accepts a metapackage that requires every other package', function (): void {
    expect(violations(monorepoFixture(fn(string $root) => addBundle($root))))->toBe([]);
});

it('rejects a metapackage that leaves out a published package', function (): void {
    $root = monorepoFixture(function (string $root): void {
        addGadget($root);
        publish($root, 'gadget');
        addBundle($root);
    });

    expect(violations($root))->toBe(['bundle: [metapackage] A metapackage must require every package in the split matrix of .github/workflows/ci.yml; missing "psr-components/gadget".']);
});

it('names every published package a metapackage leaves out', function (): void {
    $root = monorepoFixture(function (string $root): void {
        addGadget($root);
        publish($root, 'gadget');
        addBundle($root, change: fn(array $c): array => [...$c, 'require' => ['php' => '^8.5']]);
    });

    expect(violations($root))->toBe(['bundle: [metapackage] A metapackage must require every package in the split matrix of .github/workflows/ci.yml; missing "psr-components/gadget", "psr-components/widget".']);
});

it('does not require a metapackage to list an unpublished package', function (): void {
    $root = monorepoFixture(function (string $root): void {
        addGadget($root);
        addBundle($root);
    });

    expect(violations($root))->toBe([]);
});

it('rejects a metapackage that requires an unpublished package', function (): void {
    $root = monorepoFixture(function (string $root): void {
        addGadget($root);
        addBundle($root, change: fn(array $c): array => [...$c, 'require' => [...$c['require'], 'psr-components/gadget' => '~0.1.0']]);
    });

    expect(violations($root))->toBe(['bundle: [metapackage] A metapackage may require only published packages; "psr-components/gadget" has no entry in the split matrix of .github/workflows/ci.yml.']);
});

it('treats every package as unpublished without a CI workflow', function (): void {
    $root = monorepoFixture(function (string $root): void {
        addBundle($root, change: fn(array $c): array => [...$c, 'require' => ['php' => '^8.5']]);
        unlink($root . '/.github/workflows/ci.yml');
    });

    expect(violations($root))->toBe([]);
});

it('does not require a metapackage to list another metapackage', function (): void {
    $root = monorepoFixture(function (string $root): void {
        addBundle($root);
        addBundle($root, 'bundle2');
        publish($root, 'bundle');
        publish($root, 'bundle2');
    });

    expect(violations($root))->toBe([]);
});

it('rejects a metapackage with code', function (): void {
    $withAutoload = monorepoFixture(fn(string $root) => addBundle($root, change: fn(array $c): array => [...$c, 'autoload' => ['psr-4' => ['PsrComponents\\Bundle\\' => 'src/']]]));
    $withSource = monorepoFixture(function (string $root): void {
        addBundle($root);
        mkdir($root . '/packages/bundle/src');
    });

    expect(violations($withAutoload))->toBe(['bundle: [metapackage] A metapackage holds no code; remove "autoload".'])
        ->and(violations($withSource))->toBe(['bundle: [metapackage] A metapackage holds no code; remove src/.']);
});

it('applies the shared rules to a metapackage', function (): void {
    $root = monorepoFixture(function (string $root): void {
        addBundle($root, change: fn(array $c): array => [...$c, 'require' => ['php' => '^8.5', 'psr-components/widget' => '~0.2.0']]);
        mutateJson($root . '/composer.json', fn(array $c): array => [...$c, 'require-dev' => ['psr-components/widget' => '@dev']]);
    });

    expect(violations($root))->toBe([
        'bundle: [sibling] "psr-components/widget" must be required as "~0.1.0"; found "~0.2.0".',
        'bundle: [root] Root composer.json require-dev must contain "psr-components/bundle": "@dev".',
    ]);
});

it('requires a metapackage to pin its packages to the current minor version', function (): void {
    $root = monorepoFixture(fn(string $root) => addBundle($root, change: fn(array $c): array => [...$c, 'require' => ['php' => '^8.5', 'psr-components/widget' => '^0.1']]));

    expect(violations($root))->toBe(['bundle: [sibling] "psr-components/widget" must be required as "~0.1.0"; found "^0.1".']);
});
