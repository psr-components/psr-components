<?php

declare(strict_types=1);

use PsrComponents\Tools\Docs\PublicApi;

function apiSource(array $files): string
{
    $root = sys_get_temp_dir() . '/psr-components-api-' . bin2hex(random_bytes(6));
    $GLOBALS['psr-components-api'][] = $root;

    foreach ($files as $name => $code) {
        if (!is_dir(dirname($root . '/' . $name))) {
            mkdir(dirname($root . '/' . $name), recursive: true);
        }

        file_put_contents($root . '/' . $name, $code);
    }

    return $root;
}

afterEach(function (): void {
    foreach ($GLOBALS['psr-components-api'] ?? [] as $root) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($root);
    }

    $GLOBALS['psr-components-api'] = [];
});

it('lists the public types, methods, constants and properties outside Internal', function (): void {
    expect(PublicApi::of(__DIR__ . '/../Fixtures/valid/packages/widget/src'))
        ->toBe(['Widget', 'Widget::$size', 'Widget::LIMIT', 'Widget::resize()']);
});

it('counts interface methods and constants as public', function (): void {
    $source = apiSource(['Sizable.php' => '<?php interface Sizable { const UNIT = "cm"; function size(): int; }']);

    expect(PublicApi::of($source))->toBe(['Sizable', 'Sizable::UNIT', 'Sizable::size()']);
});

it('counts asymmetric visibility, enum cases and nested directories', function (): void {
    $source = apiSource([
        'Deep/Box.php' => '<?php final class Box { public private(set) array $items = []; protected int $hidden = 0; public static function empty(): self { return new self(); } }',
        'Shape.php' => '<?php enum Shape: string { case Round = "round"; public function label(): string { return $this->value; } }',
    ]);

    expect(PublicApi::of($source))->toBe(['Box', 'Box::$items', 'Box::empty()', 'Shape', 'Shape::Round', 'Shape::label()']);
});

it('ignores anonymous classes', function (): void {
    $source = apiSource(['Factory.php' => '<?php final class Factory { public function make(): object { return new class { public function hidden(): void {} }; } }']);

    expect(PublicApi::of($source))->toBe(['Factory', 'Factory::make()']);
});

it('qualifies types that share a short name', function (): void {
    $source = apiSource([
        'Exceptions/InvalidTime.php' => '<?php namespace App\Exceptions; final class InvalidTime { public function __construct(public string $time) {} }',
        'Testing/InvalidTime.php' => '<?php namespace App\Testing; final class InvalidTime { public function retry(): void {} }',
        'Clock.php' => '<?php namespace App; final class Clock {}',
    ]);

    expect(PublicApi::of($source))->toBe([
        'Clock',
        'Exceptions\InvalidTime',
        'Exceptions\InvalidTime::$time',
        'Testing\InvalidTime',
        'Testing\InvalidTime::retry()',
    ]);
});

it('ignores files that are not PHP', function (): void {
    expect(PublicApi::of(apiSource(['notes.txt' => 'class Nope {}'])))->toBe([]);
});

it('names the file it cannot parse', function (): void {
    $source = apiSource(['Broken.php' => '<?php final class {']);

    expect(fn() => PublicApi::of($source))->toThrow(RuntimeException::class, $source . '/Broken.php');
});
