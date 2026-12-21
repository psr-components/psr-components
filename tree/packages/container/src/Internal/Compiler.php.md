[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [container](../../README.md) / [src](../README.md) / [Internal](README.md) / `Compiler.php`

# `packages/container/src/Internal/Compiler.php`

**100.0%** of lines covered: 125 of 125.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/container/src/Internal/Compiler.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Container\Internal;
      6
      7         use Psr\Container\ContainerInterface;
      8         use PsrComponents\Container\Container;
      9
     10         /**
     11          * @internal
     12          *
     13          * @psalm-type Parameters = list<array{string, ?string, string, bool}>
     14          */
     15         final class Compiler
     16         {
     17             private const string IDENTIFIER = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/D';
     18
     19             private const string NAME = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*$/D';
     20
     21             private const string INTERNAL = '\\PsrComponents\\Container\\Internal\\';
     22
     23             private const string CONTAINER = '\\' . Container::class;
     24
     25             private const string EXCEPTIONS = '\\PsrComponents\\Container\\Exceptions\\';
     26
     27             /** @var array<string, array{int, bool, ?array<string, true>, string, bool, ?list<string>}> */
     28             private array $builders = [];
     29
     30             /**
     31              * @param array<string, array{bool, bool, Parameters}> $recipes
     32              * @param array<string, Alias|Factory|Instance|Autowired> $definitions
     33              */
+    34   164x      private function __construct(private readonly array $recipes, private readonly array $definitions) {}
     35
     36             /**
     37              * @param array<string, array{bool, bool, Parameters}> $recipes
     38              * @param array<string, Alias|Factory|Instance|Autowired> $definitions
     39              */
+    40   164x      public static function compile(array $recipes, array $definitions, ?string $class = null): string
     41             {
+    42   164x          if ($class !== null) {
+    43    26x              $parts = explode('\\', $class);
+    44    26x              $short = array_pop($parts);
     45
+    46    26x              return "<?php\n\ndeclare(strict_types=1);\n\n" . ($parts === [] ? '' : 'namespace ' . implode('\\', $parts) . ";\n\n") . "final class {$short} implements " . self::INTERNAL . "CompiledPlans\n{\n" . new self($recipes, $definitions)->body('    ') . "}\n";
     47                 }
     48
+    49   138x          $body = new self($recipes, $definitions)->body('        ');
+    50   138x          $name = 'Plans' . hash('xxh128', $body);
     51
+    52   138x          return "<?php\n\ndeclare(strict_types=1);\n\nnamespace PsrComponents\\Container\\Plans;\n\nif (!\\class_exists({$name}::class, false)) {\n    final class {$name} implements " . self::INTERNAL . "CompiledPlans\n    {\n" . $body . "    }\n}\n\nreturn {$name}::class;\n";
     53             }
     54
+    55    30x      public static function named(string $class): bool
     56             {
+    57    30x          return preg_match(self::NAME, $class) === 1;
     58             }
     59
+    60   164x      private function body(string $pad): string
     61             {
+    62   164x          foreach ($this->recipes as $class => [$lazy, $scoped, $parameters]) {
+    63   152x              if (!$lazy && !isset($this->definitions[$class]) && $this->eligible($class, $parameters, [])) {
+    64   146x                  $this->builders[$class] = [\count($this->builders), $scoped, null, $class, $scoped, $scoped ? Resolver::dependencies($parameters) : null];
     65                     }
     66                 }
     67
+    68   164x          foreach ($this->definitions as $id => $definition) {
+    69    54x              if (!$definition instanceof Autowired || $definition->lazy || !isset($this->recipes[$definition->class])) {
+    70    33x                  continue;
     71                     }
     72
+    73    23x              $class = $definition->class;
+    74    23x              [$lazy, $scoped, $parameters] = $this->recipes[$class];
+    75    23x              $names = array_fill_keys(array_keys($definition->arguments), true);
     76
+    77    23x              if (!$lazy && array_diff_key($names, array_flip(array_column($parameters, 0))) === [] && $this->eligible($class, $parameters, $names)) {
+    78    22x                  $this->builders[$id] = [\count($this->builders), $definition->scoped || $scoped, $names, $class, $scoped, ($definition->scoped || $scoped) && $names === [] ? Resolver::dependencies($parameters) : null];
     79                     }
     80                 }
     81
+    82   164x          $code = [];
+    83   164x          $arms = [];
     84
+    85   164x          foreach ($this->builders as $id => [$index, $scoped, $names, $class]) {
+    86   151x              $arms[] = "    {$index} => self::b{$index}(" . ($scoped ? '$resolver, $root, $container, $scope, $frames' : '$resolver, $root, $frames') . ($names === null || $names === [] ? '' : ', $given') . '),';
+    87   151x              $code = [...$code, '', ...$this->method($id, $index, $scoped, $names ?? [], $class, $this->recipes[$class][2])];
     88                 }
     89
+    90   164x          $code = [
+    91   164x              'public static function recipes(): array',
+    92   164x              '{',
+    93   164x              '    return [',
+    94   164x              ...self::entries($this->recipes),
+    95   164x              '    ];',
+    96   164x              '}',
+    97   164x              '',
+    98   164x              'public static function builders(): array',
+    99   164x              '{',
+   100   164x              '    return [',
+   101   164x              ...self::entries($this->builders),
+   102   164x              '    ];',
+   103   164x              '}',
+   104   164x              '',
+   105   164x              'public static function build(int $builder, ' . self::INTERNAL . 'Resolver $resolver, ' . self::CONTAINER . ' $root, ' . self::CONTAINER . ' $container, ?' . self::INTERNAL . 'Instances $scope, ' . self::INTERNAL . "Frames \$frames, array \$given): object",
+   106   164x              '{',
+   107   164x              '    return match ($builder) {',
+   108   164x              ...array_map(static fn(string $arm): string => '    ' . $arm, $arms),
+   109   164x              "        default => throw new \\LogicException('The plans hold no builder ' . \$builder . '.'),",
+   110   164x              '    };',
+   111   164x              '}',
+   112   164x              ...$code,
+   113   164x          ];
    114
+   115   164x          return implode('', array_map(static fn(string $line): string => $line === '' ? "\n" : $pad . $line . "\n", $code));
    116             }
    117
    118             /**
    119              * @param array<array-key, mixed> $entries
    120              * @return list<string>
    121              */
+   122   164x      private static function entries(array $entries): array
    123             {
+   124   164x          $lines = [];
    125
+   126   164x          foreach ($entries as $key => $value) {
+   127   152x              $lines[] = '        ' . self::export($key) . ' => ' . self::export($value) . ',';
    128                 }
    129
+   130   164x          return $lines;
    131             }
    132
    133             /**
    134              * @param Parameters $parameters
    135              * @param array<string, true> $names
    136              */
+   137   152x      private function eligible(string $class, array $parameters, array $names): bool
    138             {
+   139   152x          if (preg_match(self::NAME, $class) !== 1) {
+   140     1x              return false;
    141                 }
    142
+   143   152x          foreach ($parameters as [$name, $type, , $optional]) {
+   144   130x              if (preg_match(self::IDENTIFIER, $name) !== 1) {
+   145     1x                  return false;
    146                     }
    147
+   148   130x              if (isset($names[$name])) {
+   149    10x                  continue;
    150                     }
    151
+   152   130x              if ($type === null ? !$optional : $optional || preg_match(self::NAME, $type) !== 1) {
+   153   110x                  return false;
    154                     }
    155                 }
    156
+   157   151x          return true;
    158             }
    159
    160             /**
    161              * @param array<string, true> $names
    162              * @param Parameters $parameters
    163              * @return list<string>
    164              */
+   165   151x      private function method(string $id, int $index, bool $scoped, array $names, string $class, array $parameters): array
    166             {
+   167   151x          $key = self::export($id);
+   168   151x          $container = $scoped ? '$container' : '$root';
+   169   151x          $scope = $scoped ? '$scope' : 'null';
+   170   151x          $lines = [];
+   171   151x          $arguments = [];
+   172   151x          $named = false;
    173
+   174   151x          foreach ($parameters as $position => [$name, $type, $label]) {
+   175   127x              if (isset($names[$name])) {
+   176    10x                  $arguments[] = ($named ? $name . ': ' : '') . '$given[' . self::export($name) . ']';
    177
+   178    10x                  continue;
    179                     }
    180
+   181   127x              if ($type === null) {
+   182   108x                  $named = true;
    183
+   184   108x                  continue;
    185                     }
    186
+   187   127x              $variable = '$a' . $position;
+   188   127x              $arguments[] = ($named ? $name . ': ' : '') . $variable;
    189
+   190   127x              if ($type === ContainerInterface::class || $type === Container::class) {
+   191   110x                  $lines[] = "        {$variable} = {$container};";
    192
+   193   110x                  continue;
    194                     }
    195
+   196   127x              $target = self::export($type);
+   197   127x              $lookup = $scoped ? "\$resolver->shared[{$target}] ?? \$scope->items[{$target}]" : "\$resolver->shared[{$target}]";
+   198   127x              $direct = $this->builders[$type] ?? null;
    199
+   200   127x              if ($direct !== null && $direct[2] === null && ($scoped || !$direct[1])) {
+   201   125x                  $call = 'self::b' . $direct[0] . ($direct[1] ? '($resolver, $root, $container, $scope, $frames)' : '($resolver, $root, $frames)');
+   202   125x                  $lines[] = "        {$variable} = {$lookup} ?? (isset(\$resolver->definitions[{$target}]) ? \$resolver->make({$target}, {$container}, \$root, {$scope}, \$frames) : {$call});";
    203                     } else {
+   204   109x                  $lines[] = "        {$variable} = {$lookup} ?? \$resolver->need({$target}, " . self::export($label . ' $' . $name) . ", {$container}, \$root, {$scope}, \$frames);";
    205                     }
    206                 }
    207
+   208   151x          return [
+   209   151x              "private static function b{$index}(" . self::INTERNAL . 'Resolver $resolver, ' . self::CONTAINER . ' $root, ' . ($scoped ? self::CONTAINER . ' $container, ' . self::INTERNAL . 'Instances $scope, ' : '') . self::INTERNAL . 'Frames $frames' . ($names === [] ? '' : ', array $given') . '): object',
+   210   151x              '{',
+   211   151x              "    if (isset(\$frames->items[{$key}])) {",
+   212   151x              "        throw \$resolver->cycle(\$frames, {$key});",
+   213   151x              '    }',
+   214   151x              '',
+   215   151x              "    \$frames->items[{$key}] = " . ($scoped ? 'false' : 'true') . ';',
+   216   151x              '',
+   217   151x              '    try {',
+   218   151x              ...$lines,
+   219   151x              ...($lines === [] ? [] : ['']),
+   220   151x              '        try {',
+   221   151x              '            $service = new \\' . $class . '(' . implode(', ', $arguments) . ');',
+   222   151x              '        } catch (' . self::EXCEPTIONS . 'ResolutionFailed|' . self::EXCEPTIONS . 'CircularDependency|' . self::EXCEPTIONS . 'ScopeViolation $failure) {',
+   223   151x              '            throw $failure;',
+   224   151x              '        } catch (\\Throwable $failure) {',
+   225   151x              "            throw \$resolver->failure(\$frames, null, \\sprintf('the constructor threw %s: %s', \$failure::class, \$failure->getMessage()), \$failure);",
+   226   151x              '        }',
+   227   151x              '',
+   228   151x              '        if ($resolver->dispatcher !== null) {',
+   229   151x              "            \$resolver->created({$key}, " . self::export($class) . ', $frames);',
+   230   151x              '        }',
+   231   151x              '',
+   232   151x              '        return ' . ($scoped ? "\$scope->items[{$key}]" : "\$resolver->shared[{$key}]") . ' ??= $service;',
+   233   151x              '    } finally {',
+   234   151x              "        unset(\$frames->items[{$key}]);",
+   235   151x              '    }',
+   236   151x              '}',
+   237   151x          ];
    238             }
    239
+   240   152x      private static function export(mixed $value): string
    241             {
+   242   152x          if (!\is_array($value)) {
+   243   152x              return var_export($value, true);
    244                 }
    245
+   246   152x          $items = [];
    247
+   248   152x          foreach ($value as $key => $item) {
+   249   152x              $items[] = (array_is_list($value) ? '' : var_export($key, true) . ' => ') . self::export($item);
    250                 }
    251
+   252   152x          return '[' . implode(', ', $items) . ']';
    253             }
    254         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
