[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [event-dispatcher](../../README.md) / [src](../README.md) / [Testing](README.md) / `FakeEventDispatcher.php`

# `packages/event-dispatcher/src/Testing/FakeEventDispatcher.php`

**100.0%** of lines covered: 37 of 37.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/event-dispatcher/src/Testing/FakeEventDispatcher.php) at `7d2aeea`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\EventDispatcher\Testing;
      6
      7         use Closure;
      8         use Override;
      9         use Psr\EventDispatcher\EventDispatcherInterface;
     10         use Psr\EventDispatcher\ListenerProviderInterface;
     11         use PsrComponents\EventDispatcher\EventDispatcher;
     12         use PsrComponents\EventDispatcher\Testing\Internal\Assertions;
     13
     14         final class FakeEventDispatcher implements EventDispatcherInterface
     15         {
     16             /** @var list<object> */
     17             private array $events = [];
     18
     19             private readonly ?EventDispatcher $dispatcher;
     20
+    21   360x      public function __construct(?ListenerProviderInterface $provider = null)
     22             {
+    23   360x          $this->dispatcher = $provider instanceof ListenerProviderInterface ? new EventDispatcher($provider) : null;
     24             }
     25
     26             /**
     27              * @template T of object
     28              * @param T $event
     29              * @return T
     30              */
     31             #[Override]
+    32   270x      public function dispatch(object $event): object
     33             {
+    34   270x          $this->events[] = $event;
     35
+    36   270x          return $this->dispatcher instanceof EventDispatcher ? $this->dispatcher->dispatch($event) : $event;
     37             }
     38
     39             /** @return list<object> */
+    40   140x      public function dispatched(): array
     41             {
+    42   140x          return $this->events;
     43             }
     44
+    45     4x      public function reset(): void
     46             {
+    47     4x          $this->events = [];
     48             }
     49
+    50    37x      public function assertDispatched(string $event, ?Closure $match = null, ?int $times = null): void
     51             {
+    52    37x          if ($times !== null && $times < 0) {
+    53     1x              throw new InvalidExpectation('times', "The expected number of dispatched events must be zero or greater; got {$times}.");
     54                 }
     55
+    56    37x          $found = $this->count($event, $match);
+    57    35x          $description = self::describe($event, $match);
     58
+    59    35x          if ($times === null && $found === 0) {
+    60     1x              Assertions::fail("Expected {$description} to be dispatched. " . $this->listing());
     61                 }
     62
+    63    35x          if ($times !== null && $found !== $times) {
+    64     1x              Assertions::fail("Expected {$description} to be dispatched " . self::times($times) . ', but it was dispatched ' . self::times($found) . '. ' . $this->listing());
     65                 }
     66
+    67    34x          Assertions::pass();
     68             }
     69
+    70    16x      public function assertNotDispatched(string $event, ?Closure $match = null): void
     71             {
+    72    16x          $found = $this->count($event, $match);
     73
+    74    14x          if ($found > 0) {
+    75     1x              Assertions::fail('Expected ' . self::describe($event, $match) . ' not to be dispatched, but it was dispatched ' . self::times($found) . '. ' . $this->listing());
     76                 }
     77
+    78    13x          Assertions::pass();
     79             }
     80
+    81     5x      public function assertNothingDispatched(): void
     82             {
+    83     5x          if ($this->events !== []) {
+    84     1x              Assertions::fail('Expected nothing to be dispatched. ' . $this->listing());
     85                 }
     86
+    87     4x          Assertions::pass();
     88             }
     89
+    90    38x      private function count(string $event, ?Closure $match): int
     91             {
+    92    38x          if (!class_exists($event) && !interface_exists($event)) {
+    93     1x              throw new InvalidExpectation('event', sprintf('%s is not a class or interface, so no event can match it; check the name and that it autoloads.', addcslashes($event, "\0..\37\177")));
     94                 }
     95
+    96    37x          $found = 0;
     97
+    98    37x          foreach ($this->events as $dispatched) {
+    99    36x              if ($dispatched instanceof $event && (!$match instanceof Closure || self::matches($match, $dispatched))) {
+   100    35x                  ++$found;
    101                     }
    102                 }
    103
+   104    36x          return $found;
    105             }
    106
+   107    25x      private static function matches(Closure $match, object $event): bool
    108             {
+   109    25x          $result = $match($event);
    110
+   111    25x          if (!is_bool($result)) {
+   112     1x              throw new InvalidExpectation('match', 'The match callback must return true or false; it returned ' . get_debug_type($result) . '.');
    113                 }
    114
+   115    24x          return $result;
    116             }
    117
+   118    35x      private static function describe(string $event, ?Closure $match): string
    119             {
+   120    35x          return $match instanceof Closure ? "{$event} matching the given callback" : $event;
    121             }
    122
+   123     1x      private static function times(int $count): string
    124             {
+   125     1x          return $count === 1 ? '1 time' : "{$count} times";
    126             }
    127
+   128     1x      private function listing(): string
    129             {
+   130     1x          if ($this->events === []) {
+   131     1x              return 'Nothing was dispatched.';
    132                 }
    133
+   134     1x          return "Dispatched:\n- " . implode("\n- ", array_map(get_debug_type(...), $this->events));
    135             }
    136         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
