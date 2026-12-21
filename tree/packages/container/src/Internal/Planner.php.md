[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [container](../../README.md) / [src](../README.md) / [Internal](README.md) / `Planner.php`

# `packages/container/src/Internal/Planner.php`

**100.0%** of lines covered: 156 of 156.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/container/src/Internal/Planner.php) at `dafbbc2`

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
      7         use Psr\Container\ContainerExceptionInterface;
      8         use Psr\Container\ContainerInterface;
      9         use PsrComponents\Container\Container;
     10         use PsrComponents\Container\Exceptions\CircularDependency;
     11         use PsrComponents\Container\Exceptions\InvalidContainer;
     12         use PsrComponents\Container\Exceptions\InvalidDefinition;
     13         use PsrComponents\Container\Exceptions\NotFound;
     14         use PsrComponents\Container\Exceptions\ResolutionFailed;
     15         use PsrComponents\Container\Exceptions\ScopeViolation;
     16         use PsrComponents\Container\PlanReport;
     17         use ReflectionClass;
     18
     19         /**
     20          * @internal
     21          */
     22         final class Planner
     23         {
     24             /** @var array<string, Plan|string> */
     25             private array $plans = [];
     26
     27             /** @var array<string, array{alias: bool, scoped: bool, lazy: bool, builtin: bool, plan: ?Plan, missing: ?string, edges: list<string>, faults: list<array{?string, string}>}> */
     28             private array $nodes = [];
     29
     30             /** @var list<ContainerExceptionInterface> */
     31             private array $problems = [];
     32
     33             /** @var array<class-string, Plan> */
     34             private array $found = [];
     35
     36             /** @var array<string, true> */
     37             private array $grey = [];
     38
     39             /** @var array<string, true> */
     40             private array $black = [];
     41
     42             /** @var list<string> */
     43             private array $queue = [];
     44
     45             /**
     46              * @param array<string, Alias|Factory|Instance|Autowired> $definitions
     47              */
+    48    66x      public function __construct(private readonly array $definitions) {}
     49
     50             /**
     51              * @param list<string> $roots
     52              * @return array{PlanReport, array<class-string, array{bool, bool, list<array{string, ?string, string, bool}>}>}
     53              */
+    54    66x      public function check(array $roots): array
     55             {
+    56    66x          $strict = [];
+    57    66x          $lenient = [];
     58
+    59    66x          foreach ($roots as $root) {
+    60    64x              $root = ltrim($root, '\\');
     61
+    62    64x              if (str_ends_with($root, '\\')) {
+    63     4x                  foreach (Classes::under($root) as $class) {
+    64     4x                      $lenient[$class] = true;
     65                         }
     66                     } else {
+    67    61x                  $strict[$root] = true;
     68                     }
     69                 }
     70
+    71    66x          $problems = [];
     72
+    73    66x          foreach (array_keys($this->definitions) as $id) {
+    74    23x              $strict[$id] = true;
+    75    23x              $canonical = Reflector::name($id);
     76
+    77    23x              if ($canonical !== null && $canonical !== $id) {
+    78     1x                  $problem = new InvalidDefinition($id, \sprintf('differs from the class name %s in case, so a dependency typed %s never reaches it. Key it as %s::class.', $canonical, $canonical, $canonical));
+    79     1x                  $problems[$problem->getMessage()] = $problem;
     80                     }
     81                 }
     82
+    83    66x          $planned = [];
+    84    66x          $skipped = [];
     85
+    86    66x          foreach (array_keys($strict) as $id) {
+    87    64x              [$found, $plans] = $this->walk($id);
     88
+    89    64x              foreach ($found as $problem) {
+    90     4x                  $problems[$problem->getMessage()] ??= $problem;
     91                     }
     92
+    93    64x              $planned += $plans;
     94                 }
     95
+    96    66x          foreach (array_keys($lenient) as $class) {
+    97     4x              if (isset($strict[$class])) {
+    98     1x                  continue;
     99                     }
    100
+   101     4x              $reason = $this->unservable($class);
    102
+   103     4x              if ($reason !== null) {
+   104     4x                  $skipped[$class] = $reason;
    105
+   106     4x                  continue;
    107                     }
    108
+   109     3x              [$found, $plans] = $this->walk($class);
    110
+   111     3x              foreach ($found as $problem) {
+   112     2x                  $problems[$problem->getMessage()] ??= $problem;
    113                     }
    114
+   115     3x              $planned += $plans;
    116                 }
    117
+   118    66x          if ($problems !== []) {
+   119     7x              throw new InvalidContainer(array_values($problems));
    120                 }
    121
+   122    61x          ksort($planned);
    123
+   124    61x          return [
+   125    61x              new PlanReport(array_keys($planned), $skipped),
+   126    61x              array_map(static fn(Plan $plan): array => $plan->export(), $planned),
+   127    61x          ];
    128             }
    129
+   130     4x      private function unservable(string $class): ?string
    131             {
+   132     4x          $node = $this->node($class);
    133
+   134     4x          if ($node['missing'] !== null) {
+   135     4x              return new NotFound($class, Reasons::missing($class, $node['missing']))->getMessage();
    136                 }
    137
+   138     4x          if ($node['builtin']) {
+   139     4x              return $this->walk($class)[0][0]->getMessage();
    140                 }
    141
+   142     3x          return null;
    143             }
    144
    145             /**
    146              * @return array{list<ContainerExceptionInterface>, array<class-string, Plan>}
    147              */
+   148    66x      private function walk(string $id): array
    149             {
+   150    66x          $node = $this->node($id);
    151
+   152    66x          if ($node['missing'] !== null) {
+   153     1x              return [[new NotFound($id, Reasons::missing($id, $node['missing']))], []];
    154                 }
    155
+   156    66x          $this->problems = [];
+   157    66x          $this->found = [];
+   158    66x          $this->black = [];
+   159    66x          $this->queue = [$id];
    160
+   161    66x          while ($this->queue !== []) {
+   162    66x              $next = array_shift($this->queue);
    163
+   164    66x              if (!isset($this->black[$next])) {
+   165    66x                  $this->visit($next, []);
    166                     }
    167                 }
    168
+   169    66x          return [$this->problems, $this->found];
    170             }
    171
    172             /**
    173              * @param list<string> $stack
    174              */
+   175    66x      private function visit(string $id, array $stack): void
    176             {
+   177    66x          $node = $this->node($id);
+   178    66x          $path = [...$stack, $id];
+   179    66x          $this->grey[$id] = true;
    180
+   181    66x          if ($node['plan'] !== null) {
+   182    62x              $this->found[$node['plan']->class] = $node['plan'];
    183                 }
    184
+   185    66x          foreach ($node['faults'] as [$step, $reason]) {
+   186     6x              $full = $step === null ? $path : [...$path, $step];
+   187     6x              $this->problems[] = new ResolutionFailed($full[0], $full, $reason);
    188                 }
    189
+   190    66x          $owner = !$node['alias'] && !$node['scoped'];
    191
+   192    66x          foreach ($node['edges'] as $target) {
+   193    35x              $chain = $this->chase($target);
+   194    35x              $final = $chain[\count($chain) - 1];
    195
+   196    35x              if ($owner && $this->node($final)['scoped']) {
+   197     4x                  $this->problems[] = new ScopeViolation($id, $final, [...$path, ...$chain]);
+   198    35x              } elseif ($this->node($target)['lazy']) {
+   199     3x                  $this->queue[] = $target;
+   200    35x              } elseif (isset($this->grey[$target])) {
+   201     3x                  $at = (int) array_search($target, $path, true);
+   202     3x                  $this->problems[] = new CircularDependency([...\array_slice($path, $at), $target]);
+   203    35x              } elseif (!isset($this->black[$target])) {
+   204    35x                  $this->visit($target, $path);
    205                     }
    206                 }
    207
+   208    66x          unset($this->grey[$id]);
+   209    66x          $this->black[$id] = true;
    210             }
    211
    212             /**
    213              * @return non-empty-list<string>
    214              */
+   215    35x      private function chase(string $target): array
    216             {
+   217    35x          $chain = [$target];
    218
+   219    35x          while (true) {
+   220    35x              $node = $this->node($chain[\count($chain) - 1]);
+   221    35x              $next = $node['edges'][0] ?? null;
    222
+   223    35x              if (!$node['alias'] || $next === null || \in_array($next, $chain, true)) {
+   224    35x                  return $chain;
    225                     }
    226
+   227     3x              $chain[] = $next;
    228                 }
    229             }
    230
    231             /**
    232              * @return array{alias: bool, scoped: bool, lazy: bool, builtin: bool, plan: ?Plan, missing: ?string, edges: list<string>, faults: list<array{?string, string}>}
    233              */
+   234    66x      private function node(string $id): array
    235             {
+   236    66x          return $this->nodes[$id] ??= $this->describe($id);
    237             }
    238
    239             /**
    240              * @return array{alias: bool, scoped: bool, lazy: bool, builtin: bool, plan: ?Plan, missing: ?string, edges: list<string>, faults: list<array{?string, string}>}
    241              */
+   242    66x      private function describe(string $id): array
    243             {
+   244    66x          $node = ['alias' => false, 'scoped' => false, 'lazy' => false, 'builtin' => false, 'plan' => null, 'missing' => null, 'edges' => [], 'faults' => []];
    245
+   246    66x          if ($id === ContainerInterface::class || $id === Container::class) {
+   247     9x              return $node;
    248                 }
    249
+   250    66x          $definition = $this->definitions[$id] ?? null;
    251
+   252    66x          if ($definition instanceof Instance) {
+   253     1x              return $node;
    254                 }
    255
+   256    66x          if ($definition instanceof Factory) {
+   257     2x              return ['scoped' => $definition->scoped] + $node;
    258                 }
    259
+   260    66x          if ($definition instanceof Alias) {
+   261     7x              return $this->alias($definition->target, $node);
    262                 }
    263
+   264    66x          $given = [];
    265
+   266    66x          if ($definition instanceof Autowired) {
+   267    15x              $plan = $this->plan($definition->class);
    268
+   269    15x              if (\is_string($plan)) {
+   270     1x                  return ['faults' => [[null, Reasons::concrete($definition->class, $plan)]]] + $node;
    271                     }
    272
+   273    14x              $scoped = $definition->scoped || $plan->scoped;
+   274    14x              $lazy = $definition->lazy || $plan->lazy;
+   275    14x              $given = $definition->arguments;
    276                 } else {
+   277    60x              $plan = $this->plan($id);
    278
+   279    60x              if (\is_string($plan)) {
+   280     9x                  $canonical = Reflector::name($id);
    281
+   282     9x                  if ($canonical === ContainerInterface::class || $canonical === Container::class) {
+   283     3x                      return $node;
    284                         }
    285
+   286     6x                  return $canonical !== null && $canonical !== $id && isset($this->definitions[$canonical])
+   287     1x                      ? $this->alias($canonical, $node)
+   288     6x                      : ['missing' => $plan] + $node;
    289                     }
    290
+   291    60x              if ($plan->class !== $id) {
+   292     4x                  return $this->alias($plan->class, $node);
    293                     }
    294
+   295    57x              $scoped = $plan->scoped;
+   296    57x              $lazy = $plan->lazy;
    297                 }
    298
+   299    62x          $edges = [];
+   300    62x          $faults = [];
+   301    62x          $builtin = false;
    302
+   303    62x          if ($lazy && new ReflectionClass($plan->class)->isInternal()) {
+   304     1x              $faults[] = [null, Reasons::lazy($plan->class, \sprintf('%s is an internal class, which PHP cannot make lazy.', $plan->class))];
    305                 }
    306
+   307    62x          $names = [];
    308
+   309    62x          foreach ($plan->parameters as [$name, $class, $type, $optional]) {
+   310    31x              $names[$name] = true;
    311
+   312    31x              if (\array_key_exists($name, $given)) {
+   313     6x                  continue;
    314                     }
    315
+   316    31x              if ($class === null) {
+   317     8x                  if (!$optional) {
+   318     4x                      $faults[] = [$type . ' $' . $name, Reasons::builtin($name)];
+   319     4x                      $builtin = true;
    320                         }
    321
+   322     8x                  continue;
    323                     }
    324
+   325    31x              $known = $this->known($class);
    326
+   327    31x              if ($known === true) {
+   328    30x                  $edges[] = $class;
+   329     4x              } elseif (!$optional) {
+   330     3x                  $faults[] = [$type . ' $' . $name, Reasons::unbound($class, $known)];
    331                     }
    332                 }
    333
+   334    62x          $unknown = array_keys(array_diff_key($given, $names));
    335
+   336    62x          if ($unknown !== []) {
+   337     1x              $faults[] = [null, Reasons::arguments($unknown, $plan->class)];
    338                 }
    339
+   340    62x          return ['scoped' => $scoped, 'lazy' => $lazy, 'builtin' => $builtin, 'plan' => $plan, 'edges' => $edges, 'faults' => $faults] + $node;
    341             }
    342
    343             /**
    344              * @param array{alias: bool, scoped: bool, lazy: bool, builtin: bool, plan: ?Plan, missing: ?string, edges: list<string>, faults: list<array{?string, string}>} $node
    345              * @return array{alias: bool, scoped: bool, lazy: bool, builtin: bool, plan: ?Plan, missing: ?string, edges: list<string>, faults: list<array{?string, string}>}
    346              */
+   347     7x      private function alias(string $target, array $node): array
    348             {
+   349     7x          $known = $this->known($target);
    350
+   351     7x          return $known === true
+   352     7x              ? ['alias' => true, 'edges' => [$target]] + $node
+   353     7x              : ['alias' => true, 'faults' => [[$target, Reasons::unbound($target, $known)]]] + $node;
    354             }
    355
+   356    36x      private function known(string $class): true|string
    357             {
+   358    36x          if ($class === ContainerInterface::class || $class === Container::class || isset($this->definitions[$class])) {
+   359    15x              return true;
    360                 }
    361
+   362    35x          $plan = $this->plan($class);
    363
+   364    35x          if (!\is_string($plan)) {
+   365    31x              return true;
    366                 }
    367
+   368     7x          $canonical = Reflector::name($class);
    369
+   370     7x          return $canonical !== null && $canonical !== $class && ($canonical === ContainerInterface::class || $canonical === Container::class || isset($this->definitions[$canonical])) ? true : $plan;
    371             }
    372
+   373    66x      private function plan(string $id): Plan|string
    374             {
+   375    66x          return $this->plans[$id] ??= Reflector::plan(ltrim($id, '\\'));
    376             }
    377         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
