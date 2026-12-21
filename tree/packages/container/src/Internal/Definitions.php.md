[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [container](../../README.md) / [src](../README.md) / [Internal](README.md) / `Definitions.php`

# `packages/container/src/Internal/Definitions.php`

**100.0%** of lines covered: 42 of 42.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/container/src/Internal/Definitions.php) at `dafbbc2`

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
      7         use Closure;
      8         use PsrComponents\Container\Autowire;
      9         use PsrComponents\Container\Exceptions\InvalidDefinition;
     10         use PsrComponents\Container\Lazy;
     11         use PsrComponents\Container\Scoped;
     12
     13         /**
     14          * @internal
     15          */
     16         final class Definitions
     17         {
     18             /**
     19              * @param array<array-key, mixed> $definitions
     20              * @return array<string, Alias|Factory|Instance|Autowired>
     21              */
+    22   356x      public static function normalise(array $definitions): array
     23             {
+    24   356x          $normalised = [];
     25
+    26   356x          foreach ($definitions as $id => $value) {
+    27   153x              if (\is_int($id)) {
+    28     1x                  throw new InvalidDefinition((string) $id, 'has an integer key. Key each definition by a class or interface name, such as LoggerInterface::class => FileLogger::class.');
     29                     }
     30
+    31   152x              $id = ltrim($id, '\\');
+    32   152x              $normalised[$id] = self::one($id, $value);
     33                 }
     34
+    35   345x          return $normalised;
     36             }
     37
+    38   152x      private static function one(string $id, mixed $value): Alias|Factory|Instance|Autowired
     39             {
     40                 return match (true) {
+    41   152x              \is_string($value) => strcasecmp(ltrim($value, '\\'), $id) === 0
+    42     3x                  ? new Autowired($id)
+    43    35x                  : new Alias(ltrim($value, '\\')),
+    44   123x              $value instanceof Closure => new Factory($value),
+    45    96x              $value instanceof Autowire => self::autowire($id, $value),
+    46    74x              $value instanceof Scoped, $value instanceof Lazy => self::wrapped($id, $value),
+    47    19x              \is_object($value) => new Instance($value),
+    48   144x              default => throw new InvalidDefinition($id, \sprintf('is %s. Use a class name, a factory closure, an object, or new Autowire(...).', get_debug_type($value))),
     49                 };
     50             }
     51
+    52    58x      private static function wrapped(string $id, Scoped|Lazy $wrapper): Factory|Autowired
     53             {
+    54    58x          $scoped = false;
+    55    58x          $lazy = false;
+    56    58x          $inner = $wrapper;
     57
+    58    58x          while ($inner instanceof Scoped || $inner instanceof Lazy) {
+    59    58x              $name = $inner instanceof Scoped ? 'Scoped' : 'Lazy';
     60
+    61    58x              if ($inner instanceof Scoped ? $scoped : $lazy) {
+    62     1x                  throw new InvalidDefinition($id, \sprintf('wraps %s twice. Wrap the definition in %s once.', $name, $name));
     63                     }
     64
+    65    58x              $scoped = $scoped || $inner instanceof Scoped;
+    66    58x              $lazy = $lazy || $inner instanceof Lazy;
+    67    58x              $inner = $inner->definition;
     68                 }
     69
+    70    57x          if ($inner instanceof Closure) {
+    71    15x              if ($lazy) {
+    72     2x                  throw new InvalidDefinition($id, 'wraps a factory in Lazy. The container can only make autowired classes lazy, so have the factory return a lazy object itself, such as with ReflectionClass::newLazyGhost().');
     73                     }
     74
+    75    13x              return new Factory($inner, $scoped);
     76                 }
     77
+    78    42x          if ($inner instanceof Autowire) {
+    79    38x              $autowired = self::autowire($id, $inner);
     80
+    81    38x              return new Autowired($autowired->class, $autowired->arguments, $scoped, $lazy);
     82                 }
     83
+    84     4x          $attributes = implode(' and ', array_filter([$scoped ? '#[Scoped]' : null, $lazy ? '#[Lazy]' : null]));
     85
+    86     4x          throw new InvalidDefinition($id, $inner === null
+    87     2x              ? \sprintf('uses a wrapper without a definition. A wrapper in a definition array needs a definition, such as new Autowire(...); to mark a class, use %s on the class itself.', $attributes)
+    88     4x              : \sprintf('wraps the class name %s. Mark %s with %s instead, or wrap Autowire::of(%s::class).', $inner, $inner, $attributes, $inner));
     89             }
     90
+    91    61x      private static function autowire(string $id, Autowire $autowire): Autowired
     92             {
+    93    61x          $arguments = [];
     94
+    95    61x          foreach ($autowire->arguments as $name => $argument) {
+    96    32x              if (\is_int($name)) {
+    97     1x                  throw new InvalidDefinition($id, "passes a positional argument to Autowire. Name each argument after its constructor parameter, such as new Autowire(dsn: 'sqlite::memory:'), and build another class with Autowire::of(Other::class, ...).");
     98                     }
     99
+   100    31x              $arguments[$name] = $argument;
    101                 }
    102
+   103    60x          return new Autowired(ltrim($autowire->class ?? $id, '\\'), $arguments);
    104             }
    105         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
