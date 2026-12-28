[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [async](../README.md) / [src](README.md) / `Scope.php`

# `packages/async/src/Scope.php`

**100.0%** of lines covered: 36 of 36.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/packages/async/src/Scope.php) at `4bbf6c8`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |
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
+    17   786x      public function __construct(private Frame $frame) {}
     18
     19             /**
     20              * @template T
     21              * @param Closure(Scope): T $body
     22              * @return T
     23              */
+    24   733x      public static function open(Closure $body, float|int|null $timeout = null): mixed
     25             {
+    26   733x          return self::enter($body, $timeout === null ? null : Options::nanoseconds('timeout', $timeout), false);
     27             }
     28
     29             /**
     30              * @template T
     31              * @param Closure(Scope): T $body
     32              * @return T
     33              */
+    34    18x      public static function shield(Closure $body, float|int $timeout): mixed
     35             {
+    36    18x          return self::enter($body, Options::nanoseconds('timeout', $timeout), true);
     37             }
     38
     39             /**
     40              * @template T
     41              * @param Closure(Scope): T $body
     42              * @return T
     43              */
+    44   732x      private static function enter(Closure $body, ?int $nanoseconds, bool $shielded): mixed
     45             {
+    46   732x          $strand = Loop::strand();
     47
+    48   732x          if (!$strand instanceof Strand) {
+    49   488x              return Loop::outside(static fn(): mixed => self::enter($body, $nanoseconds, $shielded));
     50                 }
     51
+    52   732x          $frame = new Frame($strand->loop, $strand, $nanoseconds, $shielded);
     53
     54                 /** @var T */
+    55   732x          return $frame->run($body, new self($frame));
     56             }
     57
     58             /**
     59              * @template K of array-key
     60              * @template T
     61              * @param iterable<K, Closure(): T> $work
     62              * @param ?positive-int $limit
     63              * @return array<K, T>
     64              */
+    65    80x      public static function all(iterable $work, ?int $limit = null): array
     66             {
+    67    80x          Options::limit($limit);
+    68    78x          $strand = Loop::strand();
     69
+    70    78x          if (!$strand instanceof Strand) {
+    71    28x              return Loop::outside(static fn(): array => self::all($work, $limit));
     72                 }
     73
+    74    78x          $frame = new Frame($strand->loop, $strand, null, false);
     75
     76                 /** @var array<K, Strand> $strands */
+    77    78x          $strands = $frame->run(static fn(): array => $frame->gather($work, $limit), new self($frame));
+    78    71x          $values = [];
     79
+    80    71x          foreach ($strands as $key => $child) {
+    81    70x              if ($child->error instanceof Throwable) {
+    82     2x                  throw $child->error;
     83                     }
     84
     85                     /** @var T $value */
+    86    68x              $value = $child->result;
+    87    68x              $values[$key] = $value;
     88                 }
     89
+    90    69x          return $values;
     91             }
     92
     93             /**
     94              * @template T
     95              * @param iterable<Closure(): T> $work
     96              * @return T
     97              */
+    98    18x      public static function race(iterable $work): mixed
     99             {
+   100    18x          $strand = Loop::strand();
    101
+   102    18x          if (!$strand instanceof Strand) {
+   103     6x              return Loop::outside(static fn(): mixed => self::race($work));
    104                 }
    105
+   106    18x          $frame = new Frame($strand->loop, $strand, null, false);
+   107    18x          $frame->run(static function () use ($frame, $work): void {
+   108    18x              $frame->race($work);
+   109    18x          }, new self($frame));
+   110    10x          $winner = $frame->winner;
+   111    10x          $error = $winner?->error;
    112
+   113    10x          if ($error instanceof Throwable) {
+   114     2x              throw $error;
    115                 }
    116
    117                 /** @var T $result */
+   118     8x          $result = $winner?->result;
    119
+   120     8x          return $result;
    121             }
    122
    123             /**
    124              * @template T
    125              * @param Closure(): T $work
    126              * @return Task<T>
    127              */
+   128   504x      public function spawn(Closure $work, bool $eager = false): Task
    129             {
+   130   504x          return new Task($this->frame->spawn($work, $eager));
    131             }
    132
+   133   412x      public function cancel(): void
    134             {
+   135   412x          $this->frame->cancelChildren();
    136             }
    137         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
