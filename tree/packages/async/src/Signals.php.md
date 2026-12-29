[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [async](../README.md) / [src](README.md) / `Signals.php`

# `packages/async/src/Signals.php`

**100.0%** of lines covered: 48 of 48.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c86345e0c1db9c3e4799c3edba13649fc3b8766c/packages/async/src/Signals.php) at `c86345e`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-29 | added | 100.0% | [#106 feat\(async\): add sockets, TLS, UDP and signals](https://github.com/psr-components/psr-components/pull/106) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Async;
      6
      7         use PsrComponents\Async\Exceptions\InvalidOption;
      8         use PsrComponents\Async\Exceptions\MissingExtension;
      9         use PsrComponents\Async\Internal\Extensions;
     10         use PsrComponents\Async\Internal\Loop;
     11         use PsrComponents\Async\Internal\Options;
     12         use PsrComponents\Async\Internal\Queue;
     13         use PsrComponents\Async\Internal\Signalbox;
     14         use PsrComponents\Async\Internal\Strand;
     15         use Throwable;
     16
     17         final class Signals
     18         {
     19             /** @var list<int> */
     20             private array $held = [];
     21
     22             /** @var array<int, true> */
     23             private array $kept = [];
     24
     25             private readonly Queue $waiters;
     26
     27             private bool $closed = false;
     28
+    29    33x      public function __construct(int ...$signals)
     30             {
+    31    33x          if (Extensions::missing('pcntl')) {
+    32     1x              throw new MissingExtension('pcntl');
     33                 }
     34
+    35    32x          $signals = array_values($signals);
     36
+    37    32x          if ($signals === []) {
+    38     1x              throw new InvalidOption('signals', 'must name at least one signal; pass the numbers to wait for, such as SIGINT and SIGTERM');
     39                 }
     40
+    41    31x          $repeated = array_keys(array_filter(array_count_values($signals), static fn(int $count): bool => $count > 1));
     42
+    43    31x          if ($repeated !== []) {
+    44     1x              throw new InvalidOption('signals', sprintf('names %d more than once; pass each signal once', $repeated[0]));
     45                 }
     46
+    47    30x          $this->waiters = new Queue();
     48
     49                 try {
+    50    30x              foreach ($signals as $signal) {
+    51    30x                  Signalbox::hold($this, $signal);
+    52    30x                  $this->held[] = $signal;
     53                     }
+    54     5x          } catch (Throwable $error) {
+    55     5x              $this->close();
     56
+    57     5x              throw $error;
     58                 }
     59             }
     60
+    61    25x      public function __destruct()
     62             {
+    63    25x          $this->close();
     64             }
     65
+    66    21x      public function wait(float|int|null $timeout = null): ?int
     67             {
+    68    21x          $nanoseconds = $timeout === null ? null : Options::nanoseconds('timeout', $timeout);
+    69    21x          $strand = Loop::strand();
     70
+    71    21x          if (!$strand instanceof Strand) {
+    72     3x              return Loop::outside(fn(): ?int => $this->wait($timeout));
     73                 }
     74
+    75    21x          if (!$this->closed && $this->kept === []) {
+    76    21x              Signalbox::dispatch();
     77                 }
     78
+    79    21x          if ($this->closed) {
+    80     4x              return null;
     81                 }
     82
+    83    19x          $signal = array_key_first($this->kept);
     84
+    85    19x          if ($signal !== null) {
+    86     4x              unset($this->kept[$signal]);
     87
+    88     4x              return $signal;
     89                 }
     90
+    91    17x          if ($nanoseconds === 0) {
+    92     2x              return null;
     93                 }
     94
+    95    15x          $loop = $strand->loop;
+    96    15x          ++$loop->signals;
     97
     98                 try {
+    99    15x              return self::number($loop->park($this->waiters, $nanoseconds));
    100                 } finally {
+   101    15x              --$loop->signals;
    102                 }
    103             }
    104
+   105    30x      public function close(): void
    106             {
+   107    30x          if ($this->closed) {
+   108    23x              return;
    109                 }
    110
+   111    30x          $this->closed = true;
+   112    30x          $this->kept = [];
    113
+   114    30x          foreach ($this->held as $signal) {
+   115    30x              Signalbox::release($this, $signal);
    116                 }
    117
+   118    30x          while (($waiter = $this->waiters->shift()) instanceof Strand) {
+   119     2x              $waiter->loop->wake($waiter);
    120                 }
    121             }
    122
    123             /** @internal */
+   124    16x      public function deliver(int $signal): void
    125             {
+   126    16x          $waiter = $this->waiters->shift();
    127
+   128    16x          if ($waiter instanceof Strand) {
+   129    12x              $waiter->loop->wake($waiter, $signal);
    130
+   131    12x              return;
    132                 }
    133
+   134     4x          $this->kept[$signal] = true;
    135             }
    136
+   137    15x      private static function number(mixed $woken): ?int
    138             {
+   139    15x          return is_int($woken) ? $woken : null;
    140             }
    141         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
