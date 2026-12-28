[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Strand.php`

# `packages/async/src/Internal/Strand.php`

**100.0%** of lines covered: 35 of 35.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/packages/async/src/Internal/Strand.php) at `4bbf6c8`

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
     10         use Throwable;
     11
     12         /** @internal */
     13         final class Strand extends Waiter
     14         {
     15             public const int RUNNING = 0;
     16             public const int WAITING = 1;
     17             public const int READY = 2;
     18             public const int PASSING = 3;
     19
     20             /**
     21              * @psalm-var ?Fiber
     22              * @phpstan-var ?Fiber<mixed, mixed, mixed, mixed>
     23              */
     24             public ?Fiber $fiber = null;
     25
     26             public int $state = self::READY;
     27
     28             public bool $done = false;
     29
     30             public bool $cancelled = false;
     31
     32             public bool $halted = false;
     33
     34             public mixed $result = null;
     35
     36             public ?Throwable $error = null;
     37
     38             public mixed $value = null;
     39
     40             public ?Throwable $failure = null;
     41
     42             public ?Frame $frame = null;
     43
     44             public ?Strand $previousSibling = null;
     45
     46             public ?Strand $nextSibling = null;
     47
     48             public ?Queue $awaiters = null;
     49
     50             /** @var resource|closed-resource|null */
     51             public mixed $stream = null;
     52
     53             public bool $writing = false;
     54
     55             public int $deadlines = 0;
     56
+    57  1463x      public function __construct(public readonly Loop $loop, public readonly Closure $work, public readonly ?Frame $home = null) {}
     58
+    59  1462x      public function run(): void
     60             {
+    61  1462x          $this->state = self::RUNNING;
     62
     63                 try {
+    64  1462x              if ($this->cancelled) {
+    65    31x                  throw new Cancelled();
     66                     }
     67
+    68  1462x              $this->result = ($this->work)();
+    69   495x          } catch (Throwable $error) {
+    70   459x              if (!$this->error instanceof Throwable) {
+    71   453x                  $this->error = $error;
+    72    10x              } elseif (!$error instanceof Cancelled || !$this->cancelled) {
+    73     9x                  $this->loop->drop($error);
     74                     }
     75                 }
     76
+    77  1445x          $this->end();
     78             }
     79
+    80   272x      public function cancel(): void
     81             {
+    82   272x          if (!$this->done && !$this->halted) {
+    83   266x              $this->halted = true;
+    84   266x              $this->cancelFrames(null);
     85                 }
     86             }
     87
+    88   321x      public function cancelFrames(?Frame $entry): void
     89             {
+    90   321x          $start = $this->frame;
     91
+    92   321x          for ($frame = $start; $frame instanceof Frame && $frame !== $entry; $frame = $frame->outer) {
+    93    34x              if ($frame->shield) {
+    94     3x                  $start = $frame->outer;
     95                     }
     96                 }
     97
+    98   321x          for ($frame = $start; $frame instanceof Frame && $frame !== $entry; $frame = $frame->outer) {
+    99    32x              if (!$frame->cancelled) {
+   100    28x                  $frame->cancelled = true;
+   101    28x                  $frame->cancelChildren();
    102                     }
    103                 }
    104
+   105   321x          if ($start === $this->frame) {
+   106   319x              $this->cancelled = true;
    107
+   108   319x              if ($this->frame?->joining !== true) {
+   109   309x                  $this->loop->interrupt($this);
    110                     }
    111                 }
    112             }
    113
+   114  1459x      public function end(): void
    115             {
+   116  1459x          if ($this->done) {
+   117    10x              return;
    118                 }
    119
+   120  1458x          $this->finish();
+   121  1458x          $this->home?->leave($this);
    122             }
    123
+   124  1462x      public function finish(): void
    125             {
+   126  1462x          $this->done = true;
+   127  1462x          $awaiters = $this->awaiters;
    128
+   129  1462x          if ($awaiters instanceof Queue) {
+   130    38x              while (($awaiter = $awaiters->shift()) instanceof self) {
+   131    37x                  $awaiter->loop->wake($awaiter);
    132                     }
    133                 }
    134             }
    135         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
