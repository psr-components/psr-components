<?php

declare(strict_types=1);

use PsrComponents\Tools\Docs\ApiReference;

function referenceSource(array $files): string
{
    $root = sys_get_temp_dir() . '/psr-components-reference-' . bin2hex(random_bytes(6));
    $GLOBALS['psr-components-reference'][] = $root;

    foreach ($files as $name => $code) {
        if (!is_dir(dirname($root . '/' . $name))) {
            mkdir(dirname($root . '/' . $name), recursive: true);
        }

        file_put_contents($root . '/' . $name, $code);
    }

    return $root;
}

afterEach(function (): void {
    foreach ($GLOBALS['psr-components-reference'] ?? [] as $root) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($root);
    }

    $GLOBALS['psr-components-reference'] = [];
});

it('renders each public type outside Internal as a stub, in namespace order', function (): void {
    expect(ApiReference::of(__DIR__ . '/../Fixtures/valid/packages/widget/src'))->toBe(implode("\n", [
        '```php',
        'namespace PsrComponents\Widget;',
        '',
        'final class Widget',
        '{',
        '    public const int LIMIT = 10;',
        '    public function __construct(public readonly int $size = 1, int $secret = 0);',
        '    public function resize(int $size): self;',
        '}',
        '```',
        '',
        '```php',
        'namespace PsrComponents\Widget\Exceptions;',
        '',
        'final class WidgetBroken extends \RuntimeException',
        '{',
        '    public function __construct(public readonly int $size);',
        '}',
        '```',
        '',
        '```php',
        'namespace PsrComponents\Widget\Testing;',
        '',
        'final class FakeWidget',
        '{',
        '    public function assertResized(): void;',
        '}',
        '```',
    ]));
});

it('keeps full signatures and drops bodies, comments, attributes and non-public members', function (): void {
    $source = referenceSource([
        'Shapes.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Shapes;

            use App\Shapes\Internal\Sizes;
            use Countable;
            use Vendor\Tools\Loggable;

            /**
             * A shape.
             */
            #[Attribute]
            abstract readonly class Shape implements Countable, Sized
            {
                use Sizes;
                use Loggable;

                public const string UNIT = 'cm';

                protected const int HIDDEN = 1;

                public function __construct(public int $width = Shape::DEFAULT, #[SensitiveParameter] private string $secret = '') {}

                /**
                 * Counts.
                 */
                #[\Override]
                public function count(): int
                {
                    return 1;
                }

                public static function make(int &$count, Edge ...$edges): static
                {
                    return new class {};
                }

                abstract public function area(): float;

                protected function hidden(): void {}

                private function secret(): void {}
            }
            PHP,
        'Sized.php' => '<?php namespace App\Shapes; interface Sized extends \Stringable { const MAX = 10; function size(?int $precision = null): int|float; }',
        'Kind.php' => '<?php namespace App\Shapes; enum Kind: string implements Sized { case Round = "round"; case Square = "square"; const DEFAULT = self::Round; public function size(?int $precision = null): int { return 1; } private function hidden(): void {} public function __toString(): string { return $this->value; } }',
        'Box.php' => '<?php namespace App\Shapes\Boxes; use App\Shapes\Shape; final class Box { public private(set) array $items = []; protected int $hidden = 0; public static ?Shape $last = null; public int $count { get => count($this->items); } }',
        'Internal/Sizes.php' => '<?php namespace App\Shapes\Internal; /** @internal */ trait Sizes { use Measures; public int $size = 0; public function grow(): static { return $this; } public function count(): int { return 0; } private function shrink(): void {} }',
        'Internal/Measures.php' => '<?php namespace App\Shapes\Internal; trait Measures { public function measure(): float { return 1.0; } }',
        'Global.php' => '<?php final class GlobalShape extends Base { public function edge(): Edge {} }',
        'notes.txt' => 'class Nope {}',
    ]);

    expect(ApiReference::of($source))->toBe(implode("\n", [
        '```php',
        'final class GlobalShape extends Base',
        '{',
        '    public function edge(): Edge;',
        '}',
        '```',
        '',
        '```php',
        'namespace App\Shapes;',
        '',
        'enum Kind : string implements Sized',
        '{',
        '    case Round = "round";',
        '    case Square = "square";',
        '    const DEFAULT = self::Round;',
        '    public function size(?int $precision = null): int;',
        '    public function __toString(): string;',
        '}',
        '```',
        '',
        '```php',
        'namespace App\Shapes;',
        '',
        'abstract readonly class Shape implements \Countable, Sized',
        '{',
        '    public function measure(): float;',
        '    public int $size = 0;',
        '    public function grow(): static;',
        '    use \Vendor\Tools\Loggable;',
        "    public const string UNIT = 'cm';",
        "    public function __construct(public int \$width = Shape::DEFAULT, string \$secret = '');",
        '    public function count(): int;',
        '    public static function make(int &$count, Edge ...$edges): static;',
        '    abstract public function area(): float;',
        '}',
        '```',
        '',
        '```php',
        'namespace App\Shapes;',
        '',
        'interface Sized extends \Stringable',
        '{',
        '    const MAX = 10;',
        '    function size(?int $precision = null): int|float;',
        '}',
        '```',
        '',
        '```php',
        'namespace App\Shapes\Boxes;',
        '',
        'final class Box',
        '{',
        '    public private(set) array $items = [];',
        '    public static ?\App\Shapes\Shape $last = null;',
        '    public int $count {',
        '        get;',
        '    }',
        '}',
        '```',
    ]));
});

it('leaves out members marked @internal, and keeps the public properties an @internal constructor promotes', function (): void {
    $source = referenceSource([
        'Gate.php' => <<<'PHP'
            <?php

            namespace App;

            final readonly class Gate
            {
                /** @internal */
                public const int QUEUE = 1;

                public const int LIMIT = 2;

                /** @internal */
                public Queue $waiters;

                public int $opened;

                /**
                 * Built by the runtime only.
                 *
                 * @internal
                 */
                public function __construct(public readonly int $limit, private Frame $frame, int $plain = 0, readonly string $name = '') {}

                /** @internal */
                public function wakeOne(): void {}

                /** @internalised */
                public function wait(): bool {}
            }
            PHP,
    ]);

    expect(ApiReference::of($source))->toBe(implode("\n", [
        '```php',
        'namespace App;',
        '',
        'final readonly class Gate',
        '{',
        '    public const int LIMIT = 2;',
        '    public int $opened;',
        '    public readonly int $limit;',
        '    readonly string $name;',
        '    public function wait(): bool;',
        '}',
        '```',
    ]));
});

it('returns nothing for a source without public types', function (): void {
    expect(ApiReference::of(referenceSource(['Internal/Helper.php' => '<?php namespace App\Internal; final class Helper {}'])))->toBe('');
});

it('names the file it cannot parse', function (): void {
    $source = referenceSource(['Broken.php' => '<?php final class {']);

    expect(fn() => ApiReference::of($source))->toThrow(RuntimeException::class, $source . '/Broken.php');
});
