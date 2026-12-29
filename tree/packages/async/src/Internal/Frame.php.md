[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Frame.php`

# `packages/async/src/Internal/Frame.php`

**100.0%** of lines covered: 108 of 108.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c86345e0c1db9c3e4799c3edba13649fc3b8766c/packages/async/src/Internal/Frame.php) at `c86345e`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-26 | added | 100.0% | [#102 feat\(async\): add the core runtime](https://github.com/psr-components/psr-components/pull/102) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Async\Internal;
      6
      7         use Closure;
      8         use Fiber;
      9         use PsrComponents\Async\Exceptions\Cancelled;
     10         use PsrComponents\Async\Exceptions\InvalidOption;
     11         use PsrComponents\Async\Exceptions\ScopeClosed;
     12         use PsrComponents\Async\Exceptions\TimedOut;
     13         use PsrComponents\Async\Scope;
     14         use Throwable;
     15
     16         /** @internal */
     17         final class Frame extends Waiter
     18         {
     19             public ?self $outer = null;
     20
     21             public ?Strand $firstChild = null;
     22
     23             public ?Throwable $failure = null;
     24
     25             public bool $cancelled = false;
     26
     27             public bool $closed = false;
     28
     29             public bool $joining = false;
     30
     31             public int $children = 0;
     32
     33             public bool $pulling = false;
     34
     35             public bool $racing = false;
     36
     37             public ?Strand $winner = null;
     38
     39             public bool $pending = false;
     40
     41             private bool $expired = false;
     42
     43             private bool $timedOut = false;
     44
+    45  1292x      public function __construct(
     46                 public readonly Loop $loop,
     47                 public readonly Strand $owner,
     48                 public readonly ?int $timeout,
     49                 public readonly bool $shield,
+    50  1292x      ) {}
     51
     52             /**
     53              * @template T
     54              * @param Closure(Scope): T $body
     55              * @return ?T
     56              */
+    57  1292x      public function run(Closure $body, Scope $scope): mixed
     58             {
+    59  1292x          $owner = $this->owner;
+    60  1292x          $outer = $owner->frame;
+    61  1292x          $this->outer = $outer;
+    62  1292x          $owner->frame = $this;
     63
+    64  1292x          $this->cancelled = $this->shield ? !$owner->fiber instanceof Fiber : $owner->cancelled;
+    65  1292x          $owner->cancelled = $this->cancelled;
     66
+    67  1292x          if ($this->timeout !== null && !$this->cancelled) {
+    68   244x              $this->loop->deadline($this, $this->timeout);
     69                 }
     70
+    71  1292x          $value = null;
+    72  1292x          $cancelled = null;
     73
     74                 try {
     75                     try {
+    76  1292x                  $value = $body($scope);
+    77   114x              } catch (Throwable $error) {
+    78    81x                  if ($error instanceof Cancelled && $this->cancelled) {
+    79    47x                      $cancelled = $error;
     80
+    81    47x                      if ($this->expired) {
+    82    19x                          $this->timedOut = true;
     83                             }
     84                         } else {
+    85    34x                      $this->fail($error);
     86                         }
     87                     }
     88
+    89  1272x              $this->joining = true;
     90
+    91  1272x              while (($child = $this->firstChild) instanceof Strand) {
+    92   583x                  if ($owner->fiber instanceof Fiber) {
+    93   583x                      $this->loop->join($owner);
     94                         } else {
+    95     3x                      $this->loop->inline($child);
     96                         }
     97                     }
     98                 } finally {
+    99  1292x              $this->joining = false;
+   100  1292x              $this->closed = true;
    101
+   102  1292x              if ($this->slot >= 0) {
+   103   214x                  $this->loop->clear($this);
+   104  1128x              } elseif ($this->pending) {
+   105     6x                  $this->pending = false;
+   106     6x                  --$owner->deadlines;
    107                     }
    108
+   109  1292x              $owner->frame = $outer;
+   110  1292x              $owner->cancelled = $outer instanceof self ? $outer->cancelled : $owner->halted;
    111                 }
    112
+   113  1272x          if ($this->failure instanceof Throwable) {
+   114    87x              throw $this->failure;
    115                 }
    116
+   117  1211x          if ($this->timedOut) {
+   118    24x              throw new TimedOut(($this->timeout ?? 0) / 1_000_000_000);
    119                 }
    120
+   121  1194x          if ($cancelled instanceof Cancelled) {
+   122    22x              throw $cancelled;
    123                 }
    124
+   125  1189x          return $value;
    126             }
    127
+   128   996x      public function spawn(Closure $work, bool $eager): Strand
    129             {
+   130   996x          if ($this->closed) {
+   131     4x              throw new ScopeClosed();
    132                 }
    133
+   134   994x          return $this->loop->start($this, $work, $eager);
    135             }
    136
+   137   126x      public function cancel(): void
    138             {
+   139   126x          if (!$this->cancelled && !$this->closed) {
+   140   122x              $this->cancelled = true;
+   141   122x              $this->cancelChildren();
+   142   118x              $this->owner->cancelFrames($this);
    143                 }
    144             }
    145
    146             /**
    147              * @param iterable<mixed, mixed> $work
    148              * @return array<array-key, Strand>
    149              */
+   150    78x      public function gather(iterable $work, ?int $limit): array
    151             {
+   152    78x          $strands = [];
+   153    78x          $position = 0;
    154
+   155    78x          foreach ($work as $key => $item) {
+   156    77x              if (!$item instanceof Closure || (!is_int($key) && !is_string($key))) {
+   157     2x                  throw is_int($key) || is_string($key) ? self::unusable($item, $position) : self::unkeyed($key, $position);
    158                     }
    159
+   160    77x              $strands[$key] = $this->loop->start($this, $item);
    161
+   162    77x              if ($limit !== null) {
+   163     6x                  $this->vacate($limit);
    164                     }
    165
+   166    76x              ++$position;
    167                 }
    168
+   169    72x          return $strands;
    170             }
    171
    172             /** @param iterable<mixed, mixed> $work */
+   173    18x      public function race(iterable $work): void
    174             {
+   175    18x          $this->racing = true;
+   176    18x          $position = 0;
    177
    178                 try {
+   179    18x              foreach ($work as $item) {
+   180    16x                  if (!$item instanceof Closure) {
+   181     1x                      throw self::unusable($item, $position);
    182                         }
    183
+   184    16x                  $this->loop->start($this, $item);
+   185    16x                  ++$position;
    186                     }
+   187     5x          } catch (Cancelled $cancelled) {
+   188     2x              if (!$this->winner instanceof Strand) {
+   189     1x                  throw $cancelled;
    190                     }
    191
+   192     1x              return;
    193                 }
    194
+   195    13x          if ($position === 0) {
+   196     1x              throw new InvalidOption('work', 'must hold at least one closure, since a race of nothing has no winner');
    197                 }
    198             }
    199
+   200   573x      public function cancelChildren(): void
    201             {
+   202   573x          for ($child = $this->firstChild; $child instanceof Strand; $child = $child->nextSibling) {
+   203   206x              $child->cancel();
    204                 }
    205             }
    206
+   207    25x      public function expire(): void
    208             {
+   209    25x          if (!$this->cancelled) {
+   210    25x              $this->expired = true;
+   211    25x              $this->cancel();
    212                 }
    213             }
    214
+   215  1042x      public function leave(Strand $child): void
    216             {
+   217  1042x          $previous = $child->previousSibling;
+   218  1042x          $next = $child->nextSibling;
    219
+   220  1042x          if ($previous instanceof Strand) {
+   221   306x              $previous->nextSibling = $next;
    222                 } else {
+   223  1040x              $this->firstChild = $next;
    224                 }
    225
+   226  1042x          if ($next instanceof Strand) {
+   227   228x              $next->previousSibling = $previous;
    228                 }
    229
+   230  1042x          $child->previousSibling = null;
+   231  1042x          $child->nextSibling = null;
+   232  1042x          --$this->children;
+   233  1042x          $error = $child->error;
    234
+   235  1042x          if ($error instanceof Throwable) {
+   236   315x              if ($child->cancelled && $error instanceof Cancelled) {
+   237   271x                  if ($this->expired) {
+   238     5x                      $this->timedOut = true;
    239                         }
+   240    61x              } elseif ($this->winner instanceof Strand) {
+   241     4x                  $this->loop->drop($error);
    242                     } else {
+   243    59x                  $this->fail($error);
    244                     }
    245                 }
    246
+   247  1042x          if ($this->racing && !$this->winner instanceof Strand) {
+   248    16x              $this->winner = $child;
+   249    16x              $this->cancel();
    250                 }
    251
+   252  1042x          if ($this->pulling || ($this->joining && !$this->firstChild instanceof Strand)) {
+   253   584x              $this->loop->wake($this->owner);
    254                 }
    255             }
    256
+   257     6x      private function vacate(int $limit): void
    258             {
+   259     6x          while ($this->children >= $limit) {
+   260     6x              $this->pulling = true;
    261
    262                     try {
+   263     6x                  $this->loop->park();
    264                     } finally {
+   265     6x                  $this->pulling = false;
    266                     }
    267                 }
    268             }
    269
+   270     1x      private static function unkeyed(mixed $key, int $position): InvalidOption
    271             {
+   272     1x          return new InvalidOption('work', sprintf('must have int or string keys, but the key at position %d (counting from 0) is %s; yield the item under an int or a string key, or with none', $position, get_debug_type($key)));
    273             }
    274
+   275     2x      private static function unusable(mixed $item, int $position): InvalidOption
    276             {
+   277     2x          return new InvalidOption('work', sprintf('must hold only closures, but the item at position %d (counting from 0) is %s; pass a Closure, such as static fn() => ... or strlen(...)', $position, get_debug_type($item)));
    278             }
    279
+   280    91x      private function fail(Throwable $error): void
    281             {
+   282    91x          if (!$this->failure instanceof Throwable) {
+   283    91x              $this->failure = $error;
+   284    91x              $this->cancel();
    285
+   286    87x              return;
    287                 }
    288
+   289    17x          $this->loop->drop($error);
    290             }
    291         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
