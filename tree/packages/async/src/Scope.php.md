[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [async](../README.md) / [src](README.md) / `Scope.php`

# `packages/async/src/Scope.php`

**100.0%** of lines covered: 36 of 36.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/async/src/Scope.php) at `7d2aeea`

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
+    17  2442x      public function __construct(private Frame $frame) {}
     18
     19             /**
     20              * @template T
     21              * @param Closure(Scope): T $body
     22              * @return T
     23              */
+    24  2387x      public static function open(Closure $body, float|int|null $timeout = null): mixed
     25             {
+    26  2387x          return self::enter($body, $timeout === null ? null : Options::nanoseconds('timeout', $timeout), false);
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
+    44  2386x      private static function enter(Closure $body, ?int $nanoseconds, bool $shielded): mixed
     45             {
+    46  2386x          $strand = Loop::strand();
     47
+    48  2386x          if (!$strand instanceof Strand) {
+    49   728x              return Loop::outside(static fn(): mixed => self::enter($body, $nanoseconds, $shielded));
     50                 }
     51
+    52  2386x          $frame = new Frame($strand->loop, $strand, $nanoseconds, $shielded);
     53
     54                 /** @var T */
+    55  2386x          return $frame->run($body, new self($frame));
     56             }
     57
     58             /**
     59              * @template K of array-key
     60              * @template T
     61              * @param iterable<K, Closure(): T> $work
     62              * @param ?positive-int $limit
     63              * @return array<K, T>
     64              */
+    65   101x      public static function all(iterable $work, ?int $limit = null): array
     66             {
+    67   101x          Options::limit($limit);
+    68    99x          $strand = Loop::strand();
     69
+    70    99x          if (!$strand instanceof Strand) {
+    71    30x              return Loop::outside(static fn(): array => self::all($work, $limit));
     72                 }
     73
+    74    99x          $frame = new Frame($strand->loop, $strand, null, false);
     75
     76                 /** @var array<K, Strand> $strands */
+    77    99x          $strands = $frame->run(static fn(): array => $frame->gather($work, $limit), new self($frame));
+    78    92x          $values = [];
     79
+    80    92x          foreach ($strands as $key => $child) {
+    81    91x              if ($child->error instanceof Throwable) {
+    82     2x                  throw $child->error;
     83                     }
     84
     85                     /** @var T $value */
+    86    89x              $value = $child->result;
+    87    89x              $values[$key] = $value;
     88                 }
     89
+    90    90x          return $values;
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
+   128  2013x      public function spawn(Closure $work, bool $eager = false): Task
    129             {
+   130  2013x          return new Task($this->frame->spawn($work, $eager));
    131             }
    132
+   133  1420x      public function cancel(): void
    134             {
+   135  1420x          $this->frame->cancelChildren();
    136             }
    137         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
