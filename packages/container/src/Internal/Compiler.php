<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

use Psr\Container\ContainerInterface;
use PsrComponents\Container\Container;

/**
 * @internal
 *
 * @psalm-type Parameters = list<array{string, ?string, string, bool}>
 */
final class Compiler
{
    private const string IDENTIFIER = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/D';

    private const string NAME = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*$/D';

    private const string INTERNAL = '\\PsrComponents\\Container\\Internal\\';

    private const string CONTAINER = '\\' . Container::class;

    private const string EXCEPTIONS = '\\PsrComponents\\Container\\Exceptions\\';

    /** @var array<string, array{int, bool, ?array<string, true>, string, bool, ?list<string>}> */
    private array $builders = [];

    /**
     * @param array<string, array{bool, bool, Parameters}> $recipes
     * @param array<string, Alias|Factory|Instance|Autowired> $definitions
     */
    private function __construct(private readonly array $recipes, private readonly array $definitions) {}

    /**
     * @param array<string, array{bool, bool, Parameters}> $recipes
     * @param array<string, Alias|Factory|Instance|Autowired> $definitions
     */
    public static function compile(array $recipes, array $definitions, ?string $class = null): string
    {
        if ($class !== null) {
            $parts = explode('\\', $class);
            $short = array_pop($parts);

            return "<?php\n\ndeclare(strict_types=1);\n\n" . ($parts === [] ? '' : 'namespace ' . implode('\\', $parts) . ";\n\n") . "final class {$short} implements " . self::INTERNAL . "CompiledPlans\n{\n" . new self($recipes, $definitions)->body('    ') . "}\n";
        }

        $body = new self($recipes, $definitions)->body('        ');
        $name = 'Plans' . hash('xxh128', $body);

        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace PsrComponents\\Container\\Plans;\n\nif (!\\class_exists({$name}::class, false)) {\n    final class {$name} implements " . self::INTERNAL . "CompiledPlans\n    {\n" . $body . "    }\n}\n\nreturn {$name}::class;\n";
    }

    public static function named(string $class): bool
    {
        return preg_match(self::NAME, $class) === 1;
    }

    private function body(string $pad): string
    {
        foreach ($this->recipes as $class => [$lazy, $scoped, $parameters]) {
            if (!$lazy && !isset($this->definitions[$class]) && $this->eligible($class, $parameters, [])) {
                $this->builders[$class] = [\count($this->builders), $scoped, null, $class, $scoped, $scoped ? Resolver::dependencies($parameters) : null];
            }
        }

        foreach ($this->definitions as $id => $definition) {
            if (!$definition instanceof Autowired || $definition->lazy || !isset($this->recipes[$definition->class])) {
                continue;
            }

            $class = $definition->class;
            [$lazy, $scoped, $parameters] = $this->recipes[$class];
            $names = array_fill_keys(array_keys($definition->arguments), true);

            if (!$lazy && array_diff_key($names, array_flip(array_column($parameters, 0))) === [] && $this->eligible($class, $parameters, $names)) {
                $this->builders[$id] = [\count($this->builders), $definition->scoped || $scoped, $names, $class, $scoped, ($definition->scoped || $scoped) && $names === [] ? Resolver::dependencies($parameters) : null];
            }
        }

        $code = [];
        $arms = [];

        foreach ($this->builders as $id => [$index, $scoped, $names, $class]) {
            $arms[] = "    {$index} => self::b{$index}(" . ($scoped ? '$resolver, $root, $container, $scope, $frames' : '$resolver, $root, $frames') . ($names === null || $names === [] ? '' : ', $given') . '),';
            $code = [...$code, '', ...$this->method($id, $index, $scoped, $names ?? [], $class, $this->recipes[$class][2])];
        }

        $code = [
            'public static function recipes(): array',
            '{',
            '    return [',
            ...self::entries($this->recipes),
            '    ];',
            '}',
            '',
            'public static function builders(): array',
            '{',
            '    return [',
            ...self::entries($this->builders),
            '    ];',
            '}',
            '',
            'public static function build(int $builder, ' . self::INTERNAL . 'Resolver $resolver, ' . self::CONTAINER . ' $root, ' . self::CONTAINER . ' $container, ?' . self::INTERNAL . 'Instances $scope, ' . self::INTERNAL . "Frames \$frames, array \$given): object",
            '{',
            '    return match ($builder) {',
            ...array_map(static fn(string $arm): string => '    ' . $arm, $arms),
            "        default => throw new \\LogicException('The plans hold no builder ' . \$builder . '.'),",
            '    };',
            '}',
            ...$code,
        ];

        return implode('', array_map(static fn(string $line): string => $line === '' ? "\n" : $pad . $line . "\n", $code));
    }

    /**
     * @param array<array-key, mixed> $entries
     * @return list<string>
     */
    private static function entries(array $entries): array
    {
        $lines = [];

        foreach ($entries as $key => $value) {
            $lines[] = '        ' . self::export($key) . ' => ' . self::export($value) . ',';
        }

        return $lines;
    }

    /**
     * @param Parameters $parameters
     * @param array<string, true> $names
     */
    private function eligible(string $class, array $parameters, array $names): bool
    {
        if (preg_match(self::NAME, $class) !== 1) {
            return false;
        }

        foreach ($parameters as [$name, $type, , $optional]) {
            if (preg_match(self::IDENTIFIER, $name) !== 1) {
                return false;
            }

            if (isset($names[$name])) {
                continue;
            }

            if ($type === null ? !$optional : $optional || preg_match(self::NAME, $type) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, true> $names
     * @param Parameters $parameters
     * @return list<string>
     */
    private function method(string $id, int $index, bool $scoped, array $names, string $class, array $parameters): array
    {
        $key = self::export($id);
        $container = $scoped ? '$container' : '$root';
        $scope = $scoped ? '$scope' : 'null';
        $lines = [];
        $arguments = [];
        $named = false;

        foreach ($parameters as $position => [$name, $type, $label]) {
            if (isset($names[$name])) {
                $arguments[] = ($named ? $name . ': ' : '') . '$given[' . self::export($name) . ']';

                continue;
            }

            if ($type === null) {
                $named = true;

                continue;
            }

            $variable = '$a' . $position;
            $arguments[] = ($named ? $name . ': ' : '') . $variable;

            if ($type === ContainerInterface::class || $type === Container::class) {
                $lines[] = "        {$variable} = {$container};";

                continue;
            }

            $target = self::export($type);
            $lookup = $scoped ? "\$resolver->shared[{$target}] ?? \$scope->items[{$target}]" : "\$resolver->shared[{$target}]";
            $direct = $this->builders[$type] ?? null;

            if ($direct !== null && $direct[2] === null && ($scoped || !$direct[1])) {
                $call = 'self::b' . $direct[0] . ($direct[1] ? '($resolver, $root, $container, $scope, $frames)' : '($resolver, $root, $frames)');
                $lines[] = "        {$variable} = {$lookup} ?? (isset(\$resolver->definitions[{$target}]) ? \$resolver->make({$target}, {$container}, \$root, {$scope}, \$frames) : {$call});";
            } else {
                $lines[] = "        {$variable} = {$lookup} ?? \$resolver->need({$target}, " . self::export($label . ' $' . $name) . ", {$container}, \$root, {$scope}, \$frames);";
            }
        }

        return [
            "private static function b{$index}(" . self::INTERNAL . 'Resolver $resolver, ' . self::CONTAINER . ' $root, ' . ($scoped ? self::CONTAINER . ' $container, ' . self::INTERNAL . 'Instances $scope, ' : '') . self::INTERNAL . 'Frames $frames' . ($names === [] ? '' : ', array $given') . '): object',
            '{',
            "    if (isset(\$frames->items[{$key}])) {",
            "        throw \$resolver->cycle(\$frames, {$key});",
            '    }',
            '',
            "    \$frames->items[{$key}] = " . ($scoped ? 'false' : 'true') . ';',
            '',
            '    try {',
            ...$lines,
            ...($lines === [] ? [] : ['']),
            '        try {',
            '            $service = new \\' . $class . '(' . implode(', ', $arguments) . ');',
            '        } catch (' . self::EXCEPTIONS . 'ResolutionFailed|' . self::EXCEPTIONS . 'CircularDependency|' . self::EXCEPTIONS . 'ScopeViolation $failure) {',
            '            throw $failure;',
            '        } catch (\\Throwable $failure) {',
            "            throw \$resolver->failure(\$frames, null, \\sprintf('the constructor threw %s: %s', \$failure::class, \$failure->getMessage()), \$failure);",
            '        }',
            '',
            '        if ($resolver->dispatcher !== null) {',
            "            \$resolver->created({$key}, " . self::export($class) . ', $frames);',
            '        }',
            '',
            '        return ' . ($scoped ? "\$scope->items[{$key}]" : "\$resolver->shared[{$key}]") . ' ??= $service;',
            '    } finally {',
            "        unset(\$frames->items[{$key}]);",
            '    }',
            '}',
        ];
    }

    private static function export(mixed $value): string
    {
        if (!\is_array($value)) {
            return var_export($value, true);
        }

        $items = [];

        foreach ($value as $key => $item) {
            $items[] = (array_is_list($value) ? '' : var_export($key, true) . ' => ') . self::export($item);
        }

        return '[' . implode(', ', $items) . ']';
    }
}
