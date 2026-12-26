[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [async](../README.md) / [src](README.md) / `Scope.php`

# `packages/async/src/Scope.php`

**100.0%** of lines covered: 41 of 41.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2b67f7238d857c50d45619720f824a7cd25b920b/packages/async/src/Scope.php) at `2b67f72`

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
      5         namespace PsrComponents\Async;
      6
      7         use Closure;
      8         use PsrComponents\Async\Internal\Frame;
      9         use PsrComponents\Async\Internal\Loop;
     10         use PsrComponents\Async\Internal\Options;
     11         use PsrComponents\Async\Internal\Strand;
     12         use Throwable;
     13
     14         final readonly class Scope
     15         {
     16             /** @internal */
+    17   204x      public function __construct(private Frame $frame) {}
     18
     19             /**
     20              * @template T
     21              * @param Closure(Scope): T $body
     22              * @return T
     23              */
+    24   167x      public static function open(Closure $body, float|int|null $timeout = null): mixed
     25             {
+    26   167x          $nanoseconds = $timeout === null ? null : Options::nanoseconds('timeout', $timeout);
+    27   164x          $strand = Loop::strand();
     28
+    29   164x          if (!$strand instanceof Strand) {
+    30    48x              return Loop::outside(static fn(): mixed => self::open($body, $timeout));
     31                 }
     32
+    33   164x          $frame = new Frame($strand->loop, $strand, $nanoseconds, false);
     34
     35                 /** @var T */
+    36   164x          return $frame->run($body, new self($frame));
     37             }
     38
     39             /**
     40              * @template T
     41              * @param Closure(Scope): T $body
     42              * @return T
     43              */
+    44    16x      public static function shield(Closure $body, float|int $timeout): mixed
     45             {
+    46    16x          $nanoseconds = Options::nanoseconds('timeout', $timeout);
+    47    13x          $strand = Loop::strand();
     48
+    49    13x          if (!$strand instanceof Strand) {
+    50     3x              return Loop::outside(static fn(): mixed => self::shield($body, $timeout));
     51                 }
     52
+    53    13x          $frame = new Frame($strand->loop, $strand, $nanoseconds, true);
     54
     55                 /** @var T */
+    56    13x          return $frame->run($body, new self($frame));
     57             }
     58
     59             /**
     60              * @template K of array-key
     61              * @template T
     62              * @param iterable<K, Closure(): T> $work
     63              * @param ?positive-int $limit
     64              * @return array<K, T>
     65              */
+    66    49x      public static function all(iterable $work, ?int $limit = null): array
     67             {
+    68    49x          Options::limit($limit);
+    69    47x          $strand = Loop::strand();
     70
+    71    47x          if (!$strand instanceof Strand) {
+    72    20x              return Loop::outside(static fn(): array => self::all($work, $limit));
     73                 }
     74
+    75    47x          $frame = new Frame($strand->loop, $strand, null, false);
     76
     77                 /** @var array<K, Strand> $strands */
+    78    47x          $strands = $frame->run(static fn(): array => $frame->gather($work, $limit), new self($frame));
+    79    40x          $values = [];
     80
+    81    40x          foreach ($strands as $key => $child) {
+    82    39x              if ($child->error instanceof Throwable) {
+    83     2x                  throw $child->error;
     84                     }
     85
     86                     /** @var T $value */
+    87    37x              $value = $child->result;
+    88    37x              $values[$key] = $value;
     89                 }
     90
+    91    38x          return $values;
     92             }
     93
     94             /**
     95              * @template T
     96              * @param iterable<Closure(): T> $work
     97              * @return T
     98              */
+    99    17x      public static function race(iterable $work): mixed
    100             {
+   101    17x          $strand = Loop::strand();
    102
+   103    17x          if (!$strand instanceof Strand) {
+   104     5x              return Loop::outside(static fn(): mixed => self::race($work));
    105                 }
    106
+   107    17x          $frame = new Frame($strand->loop, $strand, null, false);
+   108    17x          $frame->run(static function () use ($frame, $work): void {
+   109    17x              $frame->race($work);
+   110    17x          }, new self($frame));
+   111     9x          $winner = $frame->winner;
+   112     9x          $error = $winner?->error;
    113
+   114     9x          if ($error instanceof Throwable) {
+   115     2x              throw $error;
    116                 }
    117
    118                 /** @var T $result */
+   119     7x          $result = $winner?->result;
    120
+   121     7x          return $result;
    122             }
    123
    124             /**
    125              * @template T
    126              * @param Closure(): T $work
    127              * @return Task<T>
    128              */
+   129   144x      public function spawn(Closure $work): Task
    130             {
+   131   144x          return new Task($this->frame->spawn($work));
    132             }
    133
+   134     2x      public function cancel(): void
    135             {
+   136     2x          $this->frame->cancelChildren();
    137             }
    138         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
