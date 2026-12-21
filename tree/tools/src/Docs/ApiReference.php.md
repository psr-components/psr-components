[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [Docs](README.md) / `ApiReference.php`

# `tools/src/Docs/ApiReference.php`

**100.0%** of lines covered: 60 of 60.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/tools/src/Docs/ApiReference.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Tools\Docs;
      6
      7         use FilesystemIterator;
      8         use Override;
      9         use PhpParser\Error;
     10         use PhpParser\Node;
     11         use PhpParser\Node\Name;
     12         use PhpParser\Node\Name\FullyQualified;
     13         use PhpParser\Node\Param;
     14         use PhpParser\Node\PropertyHook;
     15         use PhpParser\Node\Stmt;
     16         use PhpParser\Node\Stmt\ClassConst;
     17         use PhpParser\Node\Stmt\ClassLike;
     18         use PhpParser\Node\Stmt\ClassMethod;
     19         use PhpParser\Node\Stmt\EnumCase;
     20         use PhpParser\Node\Stmt\Namespace_;
     21         use PhpParser\Node\Stmt\Property;
     22         use PhpParser\Node\Stmt\Trait_;
     23         use PhpParser\Node\Stmt\TraitUse;
     24         use PhpParser\NodeTraverser;
     25         use PhpParser\NodeVisitor\CloningVisitor;
     26         use PhpParser\NodeVisitor\NameResolver;
     27         use PhpParser\NodeVisitorAbstract;
     28         use PhpParser\ParserFactory;
     29         use PhpParser\PrettyPrinter\Standard;
     30         use RecursiveDirectoryIterator;
     31         use RecursiveIteratorIterator;
     32         use RuntimeException;
     33         use SplFileInfo;
     34
     35         final readonly class ApiReference
     36         {
+    37     9x      public static function of(string $sourceDirectory): string
     38             {
+    39     9x          $parser = new ParserFactory()->createForNewestSupportedVersion();
+    40     9x          $types = [];
+    41     9x          $traits = [];
     42
+    43     9x          foreach (self::files($sourceDirectory) as $path) {
     44                     try {
+    45     9x                  $nodes = $parser->parse((string) file_get_contents($path)) ?? [];
+    46     1x              } catch (Error $error) {
+    47     1x                  throw new RuntimeException("Cannot parse {$path}: {$error->getMessage()}", previous: $error);
     48                     }
     49
+    50     8x              foreach (new NodeTraverser(new NameResolver())->traverse($nodes) as $node) {
+    51     8x                  $namespace = $node instanceof Namespace_ ? (string) $node->name : '';
     52
+    53     8x                  foreach ($node instanceof Namespace_ ? $node->stmts : [$node] as $type) {
+    54     8x                      if (!$type instanceof ClassLike) {
+    55     7x                          continue;
     56                             }
     57
+    58     8x                      if ($type instanceof Trait_) {
+    59     2x                          $traits[ltrim("{$namespace}\\{$type->name}", '\\')] = $type;
     60                             }
     61
+    62     8x                      if (!in_array('Internal', explode('\\', $namespace), true)) {
+    63     6x                          $types[] = [$namespace, $type];
     64                             }
     65                         }
     66                     }
     67                 }
     68
+    69     8x          usort($types, static fn(array $a, array $b): int => [$a[0], (string) $a[1]->name] <=> [$b[0], (string) $b[1]->name]);
     70
+    71     8x          return implode("\n\n", array_map(static fn(array $type): string => self::render($type[0], $type[1], $traits), $types));
     72             }
     73
     74             /**
     75              * @return list<string>
     76              */
+    77     9x      private static function files(string $directory): array
     78             {
+    79     9x          $paths = [];
     80
     81                 /** @var iterable<SplFileInfo> $files */
+    82     9x          $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
     83
+    84     9x          foreach ($files as $file) {
+    85     9x              if ('php' === $file->getExtension()) {
+    86     9x                  $paths[] = $file->getPathname();
     87                     }
     88                 }
     89
+    90     9x          sort($paths);
     91
+    92     9x          return $paths;
     93             }
     94
     95             /**
     96              * @param array<string, Trait_> $traits
     97              */
+    98     6x      private static function render(string $namespace, ClassLike $type, array $traits): string
     99             {
+   100     6x          $declared = array_map(static fn(ClassMethod $method): string => $method->name->toLowerString(), $type->getMethods());
+   101     6x          $stub = clone $type;
+   102     6x          $stub->stmts = self::members($type, $traits, $declared);
+   103     6x          $stub = new NodeTraverser(new CloningVisitor(), self::stubber($namespace))->traverse([$stub]);
    104
+   105     6x          return "```php\n" . ('' === $namespace ? '' : "namespace {$namespace};\n\n") . new Standard()->prettyPrint($stub) . "\n```";
    106             }
    107
    108             /**
    109              * @param array<string, Trait_> $traits
    110              * @param list<string> $declared
    111              *
    112              * @return list<Stmt>
    113              */
+   114     6x      private static function members(ClassLike $type, array $traits, array $declared): array
    115             {
+   116     6x          $members = [];
    117
+   118     6x          foreach ($type->stmts as $member) {
+   119     6x              if ($member instanceof TraitUse) {
+   120     2x                  foreach ($member->traits as $name) {
+   121     2x                      $trait = $traits[$name->toString()] ?? null;
    122
+   123     2x                      if (null === $trait) {
+   124     1x                          $members[] = new TraitUse([$name]);
    125
+   126     1x                          continue;
    127                             }
    128
+   129     2x                      foreach (self::members($trait, $traits, $declared) as $inherited) {
+   130     2x                          if (!$inherited instanceof ClassMethod || !in_array($inherited->name->toLowerString(), $declared, true)) {
+   131     2x                              $members[] = $inherited;
    132                                 }
    133                             }
    134                         }
    135
+   136     2x                  continue;
    137                     }
    138
+   139     6x              if ($member instanceof EnumCase || (($member instanceof ClassConst || $member instanceof Property || $member instanceof ClassMethod) && $member->isPublic())) {
+   140     6x                  $members[] = $member;
    141                     }
    142                 }
    143
+   144     6x          return $members;
    145             }
    146
+   147     6x      private static function stubber(string $namespace): NodeVisitorAbstract
    148             {
+   149     6x          return new class ($namespace) extends NodeVisitorAbstract {
+   150     6x              public function __construct(private readonly string $namespace) {}
    151
    152                     #[Override]
    153                     public function enterNode(Node $node): ?Node
    154                     {
+   155     6x                  $node->setAttribute('comments', []);
    156
+   157     6x                  if ($node instanceof ClassLike || $node instanceof ClassMethod || $node instanceof ClassConst || $node instanceof Property || $node instanceof EnumCase || $node instanceof Param || $node instanceof PropertyHook) {
+   158     6x                      $node->attrGroups = [];
    159                         }
    160
+   161     6x                  if ($node instanceof ClassMethod) {
+   162     6x                      $node->stmts = null;
    163                         }
    164
+   165     6x                  if ($node instanceof PropertyHook) {
+   166     2x                      $node->body = null;
    167                         }
    168
+   169     6x                  if ($node instanceof Param && !$node->isPublic()) {
+   170     6x                      $node->flags = 0;
    171                         }
    172
+   173     6x                  if ($node instanceof FullyQualified && str_starts_with($node->toString(), ltrim("{$this->namespace}\\", '\\'))) {
+   174     2x                      return new Name(substr($node->toString(), '' === $this->namespace ? 0 : strlen($this->namespace) + 1));
    175                         }
    176
+   177     6x                  return null;
    178                     }
+   179     6x          };
    180             }
    181         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
