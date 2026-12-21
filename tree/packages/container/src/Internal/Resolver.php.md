[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [container](../../README.md) / [src](../README.md) / [Internal](README.md) / `Resolver.php`

# `packages/container/src/Internal/Resolver.php`

**100.0%** of lines covered: 213 of 213.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/container/src/Internal/Resolver.php) at `dafbbc2`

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
      7         use Error;
      8         use Fiber;
      9         use Psr\Container\ContainerInterface;
     10         use Psr\EventDispatcher\EventDispatcherInterface;
     11         use PsrComponents\Container\Container;
     12         use PsrComponents\Container\Events\ServiceCreated;
     13         use PsrComponents\Container\Exceptions\CircularDependency;
     14         use PsrComponents\Container\Exceptions\NotFound;
     15         use PsrComponents\Container\Exceptions\ResolutionFailed;
     16         use PsrComponents\Container\Exceptions\ScopeViolation;
     17         use ReflectionClass;
     18         use Throwable;
     19         use WeakMap;
     20
     21         /**
     22          * @internal
     23          *
     24          * @psalm-type Parameters = list<array{string, ?string, string, bool}>
     25          * @psalm-type Recipe = array{0: bool, 1: bool, 2: Parameters, 3?: class-string}
     26          */
     27         final class Resolver
     28         {
     29             /** @var array<string, object> */
     30             public array $shared = [];
     31
     32             /** @var array<string, Recipe|string> */
     33             private array $plans;
     34
     35             /** @var array<string, array{int, bool, ?array<string, true>, class-string, bool, ?list<string>}> */
     36             private readonly array $builders;
     37
     38             private readonly Frames $main;
     39
     40             /** @var ?WeakMap<object, Frames> */
     41             private ?WeakMap $fibers = null;
     42
     43             /** @var array<string, array{class-string, list<string>}|false> */
     44             private array $repeats = [];
     45
     46             /**
     47              * @param array<string, Alias|Factory|Instance|Autowired> $definitions
     48              * @param array<class-string, array{bool, bool, Parameters}> $planned
     49              * @param ?class-string<CompiledPlans> $compiled
     50              */
+    51   345x      public function __construct(
     52                 public readonly array $definitions = [],
     53                 public readonly ?EventDispatcherInterface $dispatcher = null,
     54                 array $planned = [],
     55                 private readonly ?string $compiled = null,
     56             ) {
+    57   345x          $this->plans = $planned;
+    58   345x          $this->builders = $compiled === null ? [] : $compiled::builders();
+    59   345x          $this->main = new Frames();
     60             }
     61
+    62   303x      public function resolve(string $id, Container $container, Container $root, ?Instances $scope): object
     63             {
+    64   303x          $frames = $this->frames();
     65
+    66   303x          if ($scope instanceof Instances && isset($this->repeats[$id])) {
+    67    77x              return $this->repeat($id, $scope, $frames) ?? $this->make($id, $container, $root, $scope, $frames);
     68                 }
     69
+    70   303x          return $this->make($id, $container, $root, $scope, $frames);
     71             }
     72
+    73   303x      public function make(string $id, Container $container, Container $root, ?Instances $scope, Frames $frames): object
     74             {
+    75   303x          if ($id === ContainerInterface::class || $id === Container::class) {
+    76    16x              return $container;
     77                 }
     78
+    79   300x          $definition = $this->definitions[$id] ?? null;
+    80   300x          $builder = $this->builders[$id] ?? null;
     81
+    82   300x          if ($builder !== null && $this->compiled !== null && ($definition === null
+    83   145x              ? $builder[2] === null
+    84    40x              : $definition instanceof Autowired
+    85    40x                  && $builder[2] !== null
+    86    40x                  && $definition->class === $builder[3]
+    87    40x                  && !$definition->lazy
+    88    40x                  && $builder[1] === ($definition->scoped || $builder[4])
+    89   300x                  && ($definition->arguments === [] ? $builder[2] === [] : \count($definition->arguments) === \count($builder[2]) && array_diff_key($definition->arguments, $builder[2]) === []))) {
+    90   151x              $arguments = $definition instanceof Autowired ? $definition->arguments : [];
     91
+    92   151x              if (!$builder[1]) {
+    93   107x                  return $this->compiled::build($builder[0], $this, $root, $root, null, $frames, $arguments);
     94                     }
     95
+    96    90x              if (!$scope instanceof Instances) {
+    97    22x                  throw $this->violation($frames, $id);
     98                     }
     99
+   100    81x              $service = $this->compiled::build($builder[0], $this, $root, $container, $scope, $frames, $arguments);
    101
+   102    80x              if ($builder[5] !== null) {
+   103    69x                  $this->repeats[$id] ??= [$builder[3], $builder[5]];
    104                     }
    105
+   106    80x              return $service;
    107                 }
    108
+   109   208x          if ($scope instanceof Instances && isset($this->repeats[$id])) {
+   110    12x              $service = $this->repeat($id, $scope, $frames);
    111
+   112    12x              if ($service !== null) {
+   113     5x                  return $service;
    114                     }
    115                 }
    116
+   117   208x          $given = [];
+   118   208x          $factory = null;
    119
+   120   208x          if ($definition === null) {
+   121   123x              $plan = $this->plans[$id] ?? $this->plan($id);
    122
+   123   123x              if (\is_string($plan)) {
+   124    40x                  $canonical = Reflector::name($id);
    125
+   126    40x                  if ($canonical === ContainerInterface::class || $canonical === Container::class) {
+   127     3x                      return $container;
    128                         }
    129
+   130    37x                  if ($canonical !== null && $canonical !== $id && isset($this->definitions[$canonical])) {
+   131     3x                      return $this->alias($id, $canonical, $container, $root, $scope, $frames);
    132                         }
    133
+   134    34x                  throw $frames->items === []
+   135    21x                      ? new NotFound($id, Reasons::missing($id, $plan))
+   136    34x                      : $this->failure($frames, $id, Reasons::unbound($id, $plan));
    137                     }
    138
+   139    90x              $class = $plan[3] ?? $id;
    140
+   141    90x              if ($class !== $id) {
+   142     6x                  return $this->alias($id, $class, $container, $root, $scope, $frames);
    143                     }
    144
+   145    85x              $scoped = $plan[1];
+   146    85x              $lazy = $plan[0];
+   147   115x          } elseif ($definition instanceof Instance) {
+   148    11x              return $this->shared[$id] = $definition->instance;
+   149   110x          } elseif ($definition instanceof Alias) {
+   150    25x              return $this->alias($id, $definition->target, $container, $root, $scope, $frames);
+   151    87x          } elseif ($definition instanceof Factory) {
+   152    41x              $factory = $definition;
+   153    41x              $plan = [false, $definition->scoped, []];
+   154    41x              $class = $id;
+   155    41x              $scoped = $definition->scoped;
+   156    41x              $lazy = false;
    157                 } else {
+   158    47x              $class = $definition->class;
+   159    47x              $plan = $this->plans[$class] ?? $this->plan($class);
    160
+   161    47x              if (\is_string($plan)) {
+   162     3x                  throw $this->failure($frames, $id, Reasons::concrete($class, $plan));
    163                     }
    164
+   165    44x              $scoped = $definition->scoped || $plan[1];
+   166    44x              $lazy = $definition->lazy || $plan[0];
+   167    44x              $given = $definition->arguments;
    168                 }
    169
+   170   154x          if (!$scoped) {
+   171   124x              $container = $root;
+   172   124x              $scope = null;
+   173    60x          } elseif (!$scope instanceof Instances) {
+   174    10x              throw $this->violation($frames, $id);
    175                 }
    176
    177                 /** @var class-string $class */
+   178   105x          $service = match (true) {
+   179   152x              $factory instanceof Factory => $this->call($id, $factory, $container, !$scoped, $frames),
+   180   119x              $lazy => $this->ghost($id, $class, $plan[2], $given, $container, $root, $scope, !$scoped, $frames),
+   181    92x              default => $this->build($id, $class, $plan[2], $given, $container, $root, $scope, !$scoped, $frames),
    182                 };
    183
+   184   105x          if ($scope instanceof Instances) {
+   185    54x              if (!$factory instanceof Factory && !$lazy && $given === [] && !isset($this->repeats[$id])) {
+   186    31x                  $dependencies = self::dependencies($plan[2]);
+   187    31x                  $this->repeats[$id] = $dependencies === null ? false : [$class, $dependencies];
    188                     }
    189
+   190    54x              return $scope->items[$id] ??= $service;
    191                 }
    192
+   193    78x          return $this->shared[$id] ??= $service;
    194             }
    195
+   196    80x      private function repeat(string $id, Instances $scope, Frames $frames): ?object
    197             {
+   198    80x          $repeat = $this->repeats[$id];
    199
+   200    80x          if ($repeat === false) {
+   201     6x              return null;
    202                 }
    203
+   204    76x          [$class, $dependencies] = $repeat;
+   205    76x          $arguments = [];
    206
+   207    76x          foreach ($dependencies as $dependency) {
+   208    54x              $argument = $this->shared[$dependency] ?? $scope->items[$dependency] ?? null;
    209
+   210    54x              if ($argument === null) {
+   211    12x                  return null;
    212                     }
    213
+   214    47x              $arguments[] = $argument;
    215                 }
    216
+   217    70x          if (isset($frames->items[$id])) {
+   218     8x              throw $this->cycle($frames, $id);
    219                 }
    220
+   221    70x          $frames->items[$id] = false;
    222
    223                 try {
    224                     try {
+   225    70x                  $service = new $class(...$arguments);
+   226    17x              } catch (ResolutionFailed|CircularDependency|ScopeViolation $failure) {
+   227    12x                  throw $failure;
+   228     5x              } catch (Throwable $failure) {
+   229     5x                  throw $this->failure($frames, null, \sprintf('the constructor threw %s: %s', $failure::class, $failure->getMessage()), $failure);
    230                     }
    231
+   232    53x              if ($this->dispatcher instanceof EventDispatcherInterface) {
+   233    23x                  $this->created($id, $class, $frames);
    234                     }
    235                 } finally {
+   236    70x              unset($frames->items[$id]);
    237                 }
    238
+   239    45x          return $scope->items[$id] ??= $service;
    240             }
    241
    242             /**
    243              * @param Parameters $parameters
    244              * @return ?list<string>
    245              */
+   246   143x      public static function dependencies(array $parameters): ?array
    247             {
+   248   143x          $dependencies = [];
    249
+   250   143x          foreach ($parameters as [, $type, , $optional]) {
+   251   131x              if ($type === null || $optional || $type === ContainerInterface::class || $type === Container::class) {
+   252   116x                  return null;
    253                     }
    254
+   255   131x              $dependencies[] = $type;
    256                 }
    257
+   258   141x          return $dependencies;
    259             }
    260
+   261    13x      public function need(string $type, string $step, Container $container, Container $root, ?Instances $scope, Frames $frames): object
    262             {
+   263    13x          $known = $this->known($type);
    264
+   265    13x          if (\is_string($known)) {
+   266     5x              throw $this->failure($frames, $step, Reasons::unbound($type, $known));
    267                 }
    268
+   269     8x          return $this->make($type, $container, $root, $scope, $frames);
    270             }
    271
+   272    32x      public function has(string $id): bool
    273             {
+   274    32x          if (isset($this->shared[$id]) || isset($this->definitions[$id]) || $id === ContainerInterface::class || $id === Container::class || \is_array($this->plans[$id] ?? $this->plan($id))) {
+   275    14x              return true;
    276                 }
    277
+   278    26x          $canonical = Reflector::name($id);
    279
+   280    26x          return $canonical !== null && $canonical !== $id && (isset($this->definitions[$canonical]) || $canonical === ContainerInterface::class || $canonical === Container::class);
    281             }
    282
+   283    28x      private function alias(string $id, string $target, Container $container, Container $root, ?Instances $scope, Frames $frames): object
    284             {
+   285    28x          if (isset($frames->items[$id])) {
+   286     3x              throw $this->cycle($frames, $id);
    287                 }
    288
+   289    28x          $frames->items[$id] = false;
    290
    291                 try {
+   292    28x              $service = $scope->items[$target] ?? $this->shared[$target] ?? $this->make($target, $container, $root, $scope, $frames);
    293                 } finally {
+   294    28x              unset($frames->items[$id]);
    295                 }
    296
+   297    22x          if (!$scope instanceof Instances || isset($this->shared[$target])) {
+   298    12x              return $this->shared[$id] ??= $service;
    299                 }
    300
+   301    10x          return $scope->items[$id] ??= $service;
    302             }
    303
    304             /**
    305              * @param class-string $class
    306              * @param Parameters $parameters
    307              * @param array<string, mixed> $given
    308              */
+   309   116x      private function build(string $id, string $class, array $parameters, array $given, Container $container, Container $root, ?Instances $scope, bool $owner, Frames $frames, ?object $ghost = null): object
    310             {
+   311   116x          if (isset($frames->items[$id])) {
+   312     5x              throw $this->cycle($frames, $id);
    313                 }
    314
+   315   116x          $frames->items[$id] = $owner;
    316
    317                 try {
+   318   116x              $arguments = [];
+   319   116x              $named = false;
    320
+   321   116x              foreach ($parameters as [$name, $type, $label, $optional]) {
+   322    98x                  if ($given !== [] && \array_key_exists($name, $given)) {
+   323    24x                      $value = $given[$name];
+   324    95x                  } elseif ($type === null) {
+   325    36x                      if (!$optional) {
+   326     7x                          throw $this->failure($frames, $label . ' $' . $name, Reasons::builtin($name));
    327                             }
    328
+   329    29x                      $named = true;
    330
+   331    29x                      continue;
    332                         } else {
+   333    72x                      $value = $this->shared[$type] ?? $scope->items[$type] ?? null;
    334
+   335    72x                      if ($value === null) {
+   336    60x                          $known = $this->known($type);
    337
+   338    60x                          if (\is_string($known)) {
+   339    10x                              if (!$optional) {
+   340     3x                                  throw $this->failure($frames, $label . ' $' . $name, Reasons::unbound($type, $known));
    341                                     }
    342
+   343     8x                              $named = true;
    344
+   345     8x                              continue;
    346                                 }
    347
+   348    54x                          $value = $this->make($type, $container, $root, $scope, $frames);
    349                             }
    350                         }
    351
+   352    77x                  if ($named) {
+   353     8x                      $arguments[$name] = $value;
    354                         } else {
+   355    71x                      $arguments[] = $value;
    356                         }
    357                     }
    358
+   359   102x              if ($given !== []) {
+   360    24x                  $unknown = array_diff_key($given, array_flip(array_column($parameters, 0)));
    361
+   362    24x                  if ($unknown !== []) {
+   363     4x                      throw $this->failure($frames, null, Reasons::arguments(array_keys($unknown), $class));
    364                         }
    365                     }
    366
    367                     try {
+   368    99x                  if ($ghost === null) {
+   369    76x                      $service = new $class(...$arguments);
    370                         } else {
+   371    28x                      new ReflectionClass($ghost)->getConstructor()?->invokeArgs($ghost, $arguments);
+   372    90x                      $service = $ghost;
    373                         }
+   374    18x              } catch (ResolutionFailed|CircularDependency|ScopeViolation $failure) {
+   375     4x                  throw $failure;
+   376    14x              } catch (Throwable $failure) {
+   377    13x                  throw $this->failure($frames, null, \sprintf('the constructor threw %s: %s', $failure::class, $failure->getMessage()), $failure);
    378                     }
    379
+   380    90x              if ($this->dispatcher instanceof EventDispatcherInterface) {
+   381    16x                  $this->created($id, $class, $frames);
    382                     }
    383
+   384    89x              return $service;
    385                 } finally {
+   386   116x              unset($frames->items[$id]);
    387                 }
    388             }
    389
    390             /**
    391              * @param class-string $class
    392              * @param Parameters $parameters
    393              * @param array<string, mixed> $given
    394              */
+   395    32x      private function ghost(string $id, string $class, array $parameters, array $given, Container $container, Container $root, ?Instances $scope, bool $owner, Frames $frames): object
    396             {
+   397    32x          $frames->items[$id] = $owner;
    398
    399                 try {
+   400    32x              return new ReflectionClass($class)->newLazyGhost(function (object $object) use ($id, $class, $parameters, $given, $container, $root, $scope, $owner): void {
+   401    29x                  $this->build($id, $class, $parameters, $given, $container, $root, $scope, $owner, $this->frames(), $object);
+   402    32x              });
+   403     3x          } catch (Error $failure) {
+   404     3x              throw $this->failure($frames, null, Reasons::lazy($class, $failure->getMessage()), $failure);
    405                 } finally {
+   406    32x              unset($frames->items[$id]);
    407                 }
    408             }
    409
+   410    41x      private function call(string $id, Factory $definition, Container $container, bool $owner, Frames $frames): object
    411             {
+   412    41x          if (isset($frames->items[$id])) {
+   413     3x              throw $this->cycle($frames, $id);
    414                 }
    415
+   416    41x          $frames->items[$id] = $owner;
    417
    418                 try {
    419                     try {
+   420    41x                  $service = ($definition->factory)($container);
+   421    18x              } catch (ResolutionFailed|CircularDependency|ScopeViolation $failure) {
+   422    10x                  throw $failure;
+   423     8x              } catch (Throwable $failure) {
+   424     8x                  throw $this->failure($frames, null, \sprintf('the factory threw %s: %s', $failure::class, $failure->getMessage()), $failure);
    425                     }
    426
+   427    26x              if (!\is_object($service)) {
+   428     3x                  throw $this->failure($frames, null, \sprintf('the factory returned %s, not an object.', get_debug_type($service)));
    429                     }
    430
+   431    23x              if ($this->dispatcher instanceof EventDispatcherInterface) {
+   432     6x                  $this->created($id, $service::class, $frames);
    433                     }
    434
+   435    20x              return $service;
    436                 } finally {
+   437    41x              unset($frames->items[$id]);
    438                 }
    439             }
    440
+   441    50x      public function created(string $id, string $class, Frames $frames): void
    442             {
    443                 try {
+   444    50x              $this->dispatcher?->dispatch(new ServiceCreated($id, $class));
+   445    11x          } catch (Throwable $failure) {
+   446    11x              throw $this->failure($frames, null, \sprintf('a ServiceCreated listener threw %s: %s', $failure::class, $failure->getMessage()), $failure);
    447                 }
    448             }
    449
    450             /**
    451              * @return true|Recipe|string
    452              */
+   453    70x      private function known(string $type): true|array|string
    454             {
+   455    70x          return isset($this->definitions[$type]) || $type === ContainerInterface::class || $type === Container::class
+   456     7x              ? true
+   457    70x              : $this->plans[$type] ?? $this->plan($type);
    458             }
    459
    460             /**
    461              * @return Recipe|string
    462              */
+   463   133x      private function plan(string $id): array|string
    464             {
+   465   133x          $plan = Reflector::plan(ltrim($id, '\\'));
    466
+   467   133x          return $this->plans[$id] = $plan instanceof Plan ? [...$plan->export(), $plan->class] : $plan;
    468             }
    469
+   470   303x      private function frames(): Frames
    471             {
+   472   303x          $current = Fiber::getCurrent();
    473
+   474   303x          if (!$current instanceof Fiber) {
+   475   290x              return $this->main;
    476                 }
    477
+   478    17x          $this->fibers ??= new WeakMap();
    479
+   480    17x          return $this->fibers[$current] ??= new Frames();
    481             }
    482
+   483    21x      public function cycle(Frames $frames, string $id): CircularDependency
    484             {
+   485    21x          $path = array_keys($frames->items);
    486
+   487    21x          return new CircularDependency([...\array_slice($path, (int) array_search($id, $path, true)), $id]);
    488             }
    489
+   490    32x      private function violation(Frames $frames, string $scoped): ScopeViolation
    491             {
+   492    32x          $owner = null;
+   493    32x          $frames = $frames->items;
    494
+   495    32x          foreach ($frames as $frame => $owns) {
+   496    20x              if ($owns) {
+   497    10x                  $owner = $frame;
    498                     }
    499                 }
    500
+   501    32x          return new ScopeViolation($owner, $scoped, [...array_keys($frames), $scoped]);
    502             }
    503
+   504    84x      public function failure(Frames $frames, ?string $step, string $reason, ?Throwable $previous = null): ResolutionFailed
    505             {
+   506    84x          $path = array_keys($frames->items);
    507
+   508    84x          if ($step !== null) {
+   509    30x              $path[] = $step;
    510                 }
    511
+   512    84x          return new ResolutionFailed($path[0] ?? '', $path, $reason, $previous);
    513             }
    514         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
