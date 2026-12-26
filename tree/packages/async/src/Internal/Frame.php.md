[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Frame.php`

# `packages/async/src/Internal/Frame.php`

**100.0%** of lines covered: 108 of 108.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2b67f7238d857c50d45619720f824a7cd25b920b/packages/async/src/Internal/Frame.php) at `2b67f72`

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
     19             public ?Frame $outer = null;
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
+    45   204x      public function __construct(
     46                 public readonly Loop $loop,
     47                 public readonly Strand $owner,
     48                 public readonly ?int $timeout,
     49                 public readonly bool $shield,
+    50   204x      ) {}
     51
     52             /**
     53              * @template T
     54              * @param Closure(Scope): T $body
     55              * @return ?T
     56              */
+    57   204x      public function run(Closure $body, Scope $scope): mixed
     58             {
+    59   204x          $owner = $this->owner;
+    60   204x          $outer = $owner->frame;
+    61   204x          $this->outer = $outer;
+    62   204x          $owner->frame = $this;
     63
+    64   204x          $this->cancelled = $this->shield ? !$owner->fiber instanceof Fiber : $owner->cancelled;
+    65   204x          $owner->cancelled = $this->cancelled;
     66
+    67   204x          if ($this->timeout !== null && !$this->cancelled) {
+    68    37x              $this->loop->deadline($this, $this->timeout);
     69                 }
     70
+    71   204x          $value = null;
+    72   204x          $cancelled = null;
     73
     74                 try {
     75                     try {
+    76   204x                  $value = $body($scope);
+    77    64x              } catch (Throwable $error) {
+    78    43x                  if ($error instanceof Cancelled && $this->cancelled) {
+    79    25x                      $cancelled = $error;
     80
+    81    25x                      if ($this->expired) {
+    82    16x                          $this->timedOut = true;
     83                             }
     84                         } else {
+    85    18x                      $this->fail($error);
     86                         }
     87                     }
     88
+    89   195x              $this->joining = true;
     90
+    91   195x              while (($child = $this->firstChild) instanceof Strand) {
+    92   137x                  if ($owner->fiber instanceof Fiber) {
+    93   137x                      $this->loop->join($owner);
     94                         } else {
+    95     2x                      $this->loop->inline($child);
     96                         }
     97                     }
     98                 } finally {
+    99   204x              $this->joining = false;
+   100   204x              $this->closed = true;
    101
+   102   204x              if ($this->slot >= 0) {
+   103    16x                  $this->loop->clear($this);
+   104   198x              } elseif ($this->pending) {
+   105     2x                  $this->pending = false;
+   106     2x                  --$owner->deadlines;
    107                     }
    108
+   109   204x              $owner->frame = $outer;
+   110   204x              $owner->cancelled = $outer instanceof self ? $outer->cancelled : $owner->halted;
    111                 }
    112
+   113   195x          if ($this->failure instanceof Throwable) {
+   114    53x              throw $this->failure;
    115                 }
    116
+   117   155x          if ($this->timedOut) {
+   118    19x              throw new TimedOut(($this->timeout ?? 0) / 1_000_000_000);
    119                 }
    120
+   121   141x          if ($cancelled instanceof Cancelled) {
+   122     8x              throw $cancelled;
    123                 }
    124
+   125   139x          return $value;
    126             }
    127
+   128   144x      public function spawn(Closure $work): Strand
    129             {
+   130   144x          if ($this->closed) {
+   131     3x              throw new ScopeClosed();
    132                 }
    133
+   134   143x          return $this->loop->start($this, $work);
    135             }
    136
+   137    86x      public function cancel(): void
    138             {
+   139    86x          if (!$this->cancelled && !$this->closed) {
+   140    82x              $this->cancelled = true;
+   141    82x              $this->cancelChildren();
+   142    78x              $this->owner->cancelFrames($this);
    143                 }
    144             }
    145
    146             /**
    147              * @param iterable<mixed, mixed> $work
    148              * @return array<array-key, Strand>
    149              */
+   150    47x      public function gather(iterable $work, ?int $limit): array
    151             {
+   152    47x          $strands = [];
+   153    47x          $position = 0;
    154
+   155    47x          foreach ($work as $key => $item) {
+   156    46x              if (!$item instanceof Closure || (!is_int($key) && !is_string($key))) {
+   157     2x                  throw is_int($key) || is_string($key) ? self::unusable($item, $position) : self::unkeyed($key, $position);
    158                     }
    159
+   160    46x              $strands[$key] = $this->loop->start($this, $item);
    161
+   162    46x              if ($limit !== null) {
+   163     6x                  $this->vacate($limit);
    164                     }
    165
+   166    45x              ++$position;
    167                 }
    168
+   169    41x          return $strands;
    170             }
    171
    172             /** @param iterable<mixed, mixed> $work */
+   173    17x      public function race(iterable $work): void
    174             {
+   175    17x          $this->racing = true;
+   176    17x          $position = 0;
    177
    178                 try {
+   179    17x              foreach ($work as $item) {
+   180    15x                  if (!$item instanceof Closure) {
+   181     1x                      throw self::unusable($item, $position);
    182                         }
    183
+   184    15x                  $this->loop->start($this, $item);
+   185    15x                  ++$position;
    186                     }
+   187     5x          } catch (Cancelled $cancelled) {
+   188     2x              if (!$this->winner instanceof Strand) {
+   189     1x                  throw $cancelled;
    190                     }
    191
+   192     1x              return;
    193                 }
    194
+   195    12x          if ($position === 0) {
+   196     1x              throw new InvalidOption('work', 'must hold at least one closure, since a race of nothing has no winner');
    197                 }
    198             }
    199
+   200    96x      public function cancelChildren(): void
    201             {
+   202    96x          for ($child = $this->firstChild; $child instanceof Strand; $child = $child->nextSibling) {
+   203    62x              $child->cancel();
    204                 }
    205             }
    206
+   207    20x      public function expire(): void
    208             {
+   209    20x          if (!$this->cancelled) {
+   210    20x              $this->expired = true;
+   211    20x              $this->cancel();
    212                 }
    213             }
    214
+   215   172x      public function leave(Strand $child): void
    216             {
+   217   172x          $previous = $child->previousSibling;
+   218   172x          $next = $child->nextSibling;
    219
+   220   172x          if ($previous instanceof Strand) {
+   221    72x              $previous->nextSibling = $next;
    222                 } else {
+   223   170x              $this->firstChild = $next;
    224                 }
    225
+   226   172x          if ($next instanceof Strand) {
+   227    54x              $next->previousSibling = $previous;
    228                 }
    229
+   230   172x          $child->previousSibling = null;
+   231   172x          $child->nextSibling = null;
+   232   172x          --$this->children;
+   233   172x          $error = $child->error;
    234
+   235   172x          if ($error instanceof Throwable) {
+   236    95x              if ($child->cancelled && $error instanceof Cancelled) {
+   237    59x                  if ($this->expired) {
+   238     3x                      $this->timedOut = true;
    239                         }
+   240    43x              } elseif ($this->winner instanceof Strand) {
+   241     4x                  $this->loop->drop($error);
    242                     } else {
+   243    41x                  $this->fail($error);
    244                     }
    245                 }
    246
+   247   172x          if ($this->racing && !$this->winner instanceof Strand) {
+   248    15x              $this->winner = $child;
+   249    15x              $this->cancel();
    250                 }
    251
+   252   172x          if ($this->pulling || ($this->joining && !$this->firstChild instanceof Strand)) {
+   253   138x              $this->loop->wake($this->owner);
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
+   280    57x      private function fail(Throwable $error): void
    281             {
+   282    57x          if (!$this->failure instanceof Throwable) {
+   283    57x              $this->failure = $error;
+   284    57x              $this->cancel();
    285
+   286    53x              return;
    287                 }
    288
+   289    17x          $this->loop->drop($error);
    290             }
    291         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
