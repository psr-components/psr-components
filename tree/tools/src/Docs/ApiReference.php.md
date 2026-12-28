[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [Docs](README.md) / `ApiReference.php`

# `tools/src/Docs/ApiReference.php`

**100.0%** of lines covered: 69 of 69.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/tools/src/Docs/ApiReference.php) at `4bbf6c8`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |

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
     11         use PhpParser\Node\Expr\Variable;
     12         use PhpParser\Node\Name;
     13         use PhpParser\Node\Name\FullyQualified;
     14         use PhpParser\Node\Param;
     15         use PhpParser\Node\PropertyHook;
     16         use PhpParser\Node\PropertyItem;
     17         use PhpParser\Node\Stmt;
     18         use PhpParser\Node\Stmt\ClassConst;
     19         use PhpParser\Node\Stmt\ClassLike;
     20         use PhpParser\Node\Stmt\ClassMethod;
     21         use PhpParser\Node\Stmt\EnumCase;
     22         use PhpParser\Node\Stmt\Namespace_;
     23         use PhpParser\Node\Stmt\Property;
     24         use PhpParser\Node\Stmt\Trait_;
     25         use PhpParser\Node\Stmt\TraitUse;
     26         use PhpParser\NodeTraverser;
     27         use PhpParser\NodeVisitor\CloningVisitor;
     28         use PhpParser\NodeVisitor\NameResolver;
     29         use PhpParser\NodeVisitorAbstract;
     30         use PhpParser\ParserFactory;
     31         use PhpParser\PrettyPrinter\Standard;
     32         use RecursiveDirectoryIterator;
     33         use RecursiveIteratorIterator;
     34         use RuntimeException;
     35         use SplFileInfo;
     36
     37         final readonly class ApiReference
     38         {
+    39    10x      public static function of(string $sourceDirectory): string
     40             {
+    41    10x          $parser = new ParserFactory()->createForNewestSupportedVersion();
+    42    10x          $types = [];
+    43    10x          $traits = [];
     44
+    45    10x          foreach (self::files($sourceDirectory) as $path) {
     46                     try {
+    47    10x                  $nodes = $parser->parse((string) file_get_contents($path)) ?? [];
+    48     1x              } catch (Error $error) {
+    49     1x                  throw new RuntimeException("Cannot parse {$path}: {$error->getMessage()}", previous: $error);
     50                     }
     51
+    52     9x              foreach (new NodeTraverser(new NameResolver())->traverse($nodes) as $node) {
+    53     9x                  $namespace = $node instanceof Namespace_ ? (string) $node->name : '';
     54
+    55     9x                  foreach ($node instanceof Namespace_ ? $node->stmts : [$node] as $type) {
+    56     9x                      if (!$type instanceof ClassLike) {
+    57     7x                          continue;
     58                             }
     59
+    60     9x                      if ($type instanceof Trait_) {
+    61     2x                          $traits[ltrim("{$namespace}\\{$type->name}", '\\')] = $type;
     62                             }
     63
+    64     9x                      if (!in_array('Internal', explode('\\', $namespace), true)) {
+    65     7x                          $types[] = [$namespace, $type];
     66                             }
     67                         }
     68                     }
     69                 }
     70
+    71     9x          usort($types, static fn(array $a, array $b): int => [$a[0], (string) $a[1]->name] <=> [$b[0], (string) $b[1]->name]);
     72
+    73     9x          return implode("\n\n", array_map(static fn(array $type): string => self::render($type[0], $type[1], $traits), $types));
     74             }
     75
     76             /**
     77              * @return list<string>
     78              */
+    79    10x      private static function files(string $directory): array
     80             {
+    81    10x          $paths = [];
     82
     83                 /** @var iterable<SplFileInfo> $files */
+    84    10x          $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
     85
+    86    10x          foreach ($files as $file) {
+    87    10x              if ('php' === $file->getExtension()) {
+    88    10x                  $paths[] = $file->getPathname();
     89                     }
     90                 }
     91
+    92    10x          sort($paths);
     93
+    94    10x          return $paths;
     95             }
     96
     97             /**
     98              * @param array<string, Trait_> $traits
     99              */
+   100     7x      private static function render(string $namespace, ClassLike $type, array $traits): string
    101             {
+   102     7x          $declared = array_map(static fn(ClassMethod $method): string => $method->name->toLowerString(), $type->getMethods());
+   103     7x          $stub = clone $type;
+   104     7x          $stub->stmts = self::members($type, $traits, $declared);
+   105     7x          $stub = new NodeTraverser(new CloningVisitor(), self::stubber($namespace))->traverse([$stub]);
    106
+   107     7x          return "```php\n" . ('' === $namespace ? '' : "namespace {$namespace};\n\n") . new Standard()->prettyPrint($stub) . "\n```";
    108             }
    109
    110             /**
    111              * @param array<string, Trait_> $traits
    112              * @param list<string> $declared
    113              *
    114              * @return list<Stmt>
    115              */
+   116     7x      private static function members(ClassLike $type, array $traits, array $declared): array
    117             {
+   118     7x          $members = [];
    119
+   120     7x          foreach ($type->stmts as $member) {
+   121     7x              if ($member instanceof TraitUse) {
+   122     2x                  foreach ($member->traits as $name) {
+   123     2x                      $trait = $traits[$name->toString()] ?? null;
    124
+   125     2x                      if (null === $trait) {
+   126     1x                          $members[] = new TraitUse([$name]);
    127
+   128     1x                          continue;
    129                             }
    130
+   131     2x                      foreach (self::members($trait, $traits, $declared) as $inherited) {
+   132     2x                          if (!$inherited instanceof ClassMethod || !in_array($inherited->name->toLowerString(), $declared, true)) {
+   133     2x                              $members[] = $inherited;
    134                                 }
    135                             }
    136                         }
    137
+   138     2x                  continue;
    139                     }
    140
+   141     7x              if ($member instanceof ClassMethod && $member->isPublic() && self::internal($member)) {
+   142     2x                  array_push($members, ...self::promoted($member));
    143
+   144     2x                  continue;
    145                     }
    146
+   147     7x              if ($member instanceof EnumCase || (($member instanceof ClassConst || $member instanceof Property || $member instanceof ClassMethod) && $member->isPublic() && !self::internal($member))) {
+   148     7x                  $members[] = $member;
    149                     }
    150                 }
    151
+   152     7x          return $members;
    153             }
    154
+   155     7x      private static function internal(Node $member): bool
    156             {
+   157     7x          return 1 === preg_match('/@internal\b/', $member->getDocComment()?->getText() ?? '');
    158             }
    159
    160             /**
    161              * @return list<Property>
    162              */
+   163     2x      private static function promoted(ClassMethod $method): array
    164             {
+   165     2x          $properties = [];
    166
+   167     2x          foreach ($method->params as $param) {
+   168     2x              if ($param->isPublic() && $param->var instanceof Variable && is_string($param->var->name)) {
+   169     2x                  $properties[] = new Property($param->flags, [new PropertyItem($param->var->name)], [], $param->type, $param->attrGroups);
    170                     }
    171                 }
    172
+   173     2x          return $properties;
    174             }
    175
+   176     7x      private static function stubber(string $namespace): NodeVisitorAbstract
    177             {
+   178     7x          return new class ($namespace) extends NodeVisitorAbstract {
+   179     7x              public function __construct(private readonly string $namespace) {}
    180
    181                     #[Override]
    182                     public function enterNode(Node $node): ?Node
    183                     {
+   184     7x                  $node->setAttribute('comments', []);
    185
+   186     7x                  if ($node instanceof ClassLike || $node instanceof ClassMethod || $node instanceof ClassConst || $node instanceof Property || $node instanceof EnumCase || $node instanceof Param || $node instanceof PropertyHook) {
+   187     7x                      $node->attrGroups = [];
    188                         }
    189
+   190     7x                  if ($node instanceof ClassMethod) {
+   191     7x                      $node->stmts = null;
    192                         }
    193
+   194     7x                  if ($node instanceof PropertyHook) {
+   195     2x                      $node->body = null;
    196                         }
    197
+   198     7x                  if ($node instanceof Param && !$node->isPublic()) {
+   199     6x                      $node->flags = 0;
    200                         }
    201
+   202     7x                  if ($node instanceof FullyQualified && str_starts_with($node->toString(), ltrim("{$this->namespace}\\", '\\'))) {
+   203     2x                      return new Name(substr($node->toString(), '' === $this->namespace ? 0 : strlen($this->namespace) + 1));
    204                         }
    205
+   206     7x                  return null;
    207                     }
+   208     7x          };
    209             }
    210         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
