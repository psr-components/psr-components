[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [event-dispatcher](../README.md) / [src](README.md) / `ListenerProvider.php`

# `packages/event-dispatcher/src/ListenerProvider.php`

**100.0%** of lines covered: 42 of 42.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/event-dispatcher/src/ListenerProvider.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\EventDispatcher;
      6
      7         use Closure;
      8         use Override;
      9         use Psr\EventDispatcher\ListenerProviderInterface;
     10         use PsrComponents\EventDispatcher\Exceptions\InvalidListener;
     11         use PsrComponents\EventDispatcher\Internal\ListenerType;
     12         use PsrComponents\EventDispatcher\Internal\Lookup;
     13         use ReflectionClass;
     14         use ReflectionFunction;
     15         use ReflectionMethod;
     16         use ReflectionObject;
     17
     18         final class ListenerProvider implements ListenerProviderInterface
     19         {
     20             /** @var list<array{types: list<string>, priority: int, listener: Closure}> */
     21             private array $entries = [];
     22
     23             private readonly Lookup $lookup;
     24
+    25    64x      public function __construct()
     26             {
+    27    64x          $this->lookup = Lookup::register($this);
     28             }
     29
+    30     2x      public function __clone()
     31             {
+    32     2x          $this->lookup = Lookup::register($this);
     33             }
     34
+    35    42x      public function listen(Closure $listener, int $priority = 0): void
     36             {
+    37    42x          $this->add(ListenerType::of(new ReflectionFunction($listener), ListenerType::describe($listener)), $listener, $priority);
     38             }
     39
+    40    15x      public function listenTo(string $event, Closure $listener, int $priority = 0): void
     41             {
+    42    15x          $description = ListenerType::describe($listener);
+    43    15x          ListenerType::known($event, $description);
+    44    15x          ListenerType::accepts(new ReflectionFunction($listener), $event, $description);
+    45    10x          $this->add([$event], $listener, $priority);
     46             }
     47
+    48     8x      public function subscribe(object $subscriber): void
     49             {
+    50     8x          $class = new ReflectionObject($subscriber);
+    51     8x          $pending = [];
     52
+    53     8x          foreach ($class->getMethods() as $method) {
+    54     8x              $attributes = $method->getAttributes(Listener::class);
     55
+    56     8x              if ($attributes === []) {
+    57     3x                  continue;
     58                     }
     59
+    60     7x              $description = $method->getDeclaringClass()->getName() . '::' . $method->getName();
     61
+    62     7x              if (!$method->isPublic()) {
+    63     1x                  throw new InvalidListener($description, 'is marked #[Listener] but is not public; make it public');
     64                     }
     65
+    66     7x              if (count($attributes) > 1) {
+    67     1x                  throw new InvalidListener($description, 'is marked #[Listener] more than once; keep one and set its priority there');
     68                     }
     69
+    70     6x              $pending[] = [
+    71     6x                  ListenerType::of($method, $description),
+    72     6x                  $method->getClosure($method->isStatic() ? null : $subscriber),
+    73     6x                  $attributes[0]->newInstance()->priority,
+    74     6x              ];
     75                 }
     76
+    77     5x          for ($parent = $class->getParentClass(); $parent instanceof ReflectionClass; $parent = $parent->getParentClass()) {
+    78     1x              foreach ($parent->getMethods(ReflectionMethod::IS_PRIVATE) as $method) {
+    79     1x                  if ($method->getDeclaringClass()->getName() === $parent->getName() && $method->getAttributes(Listener::class) !== []) {
+    80     1x                      throw new InvalidListener($parent->getName() . '::' . $method->getName(), 'is marked #[Listener] but is not public; make it public');
     81                         }
     82                     }
     83                 }
     84
+    85     4x          if ($pending === []) {
+    86     1x              throw new InvalidListener($class->getName(), 'has no methods marked #[Listener]; add #[Listener] to the methods that handle events');
     87                 }
     88
+    89     3x          foreach ($pending as [$types, $listener, $priority]) {
+    90     3x              $this->add($types, $listener, $priority);
     91                 }
     92             }
     93
     94             /** @return list<callable> */
     95             #[Override]
+    96    51x      public function getListenersForEvent(object $event): array
     97             {
+    98    51x          return $this->lookup->byClass[$event::class] ??= $this->match($event);
     99             }
    100
    101             /** @param list<string> $types */
+   102    45x      private function add(array $types, Closure $listener, int $priority): void
    103             {
+   104    45x          $this->entries[] = ['types' => $types, 'priority' => $priority, 'listener' => $listener];
+   105    45x          $this->lookup->byClass = [];
    106             }
    107
    108             /** @return list<Closure> */
+   109    51x      private function match(object $event): array
    110             {
+   111    51x          $matched = array_filter($this->entries, static function (array $entry) use ($event): bool {
+   112    45x              foreach ($entry['types'] as $type) {
+   113    45x                  if ($type === 'object' || $event instanceof $type) {
+   114    43x                      return true;
    115                         }
    116                     }
    117
+   118    18x              return false;
+   119    51x          });
    120
+   121    51x          usort($matched, static fn(array $a, array $b): int => $b['priority'] <=> $a['priority']);
    122
+   123    51x          return array_map(static fn(array $entry): Closure => $entry['listener'], $matched);
    124             }
    125         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
