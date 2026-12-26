[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Timers.php`

# `packages/async/src/Internal/Timers.php`

**100.0%** of lines covered: 55 of 55.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2b67f7238d857c50d45619720f824a7cd25b920b/packages/async/src/Internal/Timers.php) at `2b67f72`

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
      7         /** @internal */
      8         final class Timers
      9         {
     10             /** @var array<int, Waiter> */
     11             private array $heap = [];
     12             private int $size = 0;
     13             private int $counter = 0;
     14
+    15   145x      public function set(Waiter $waiter, int $due): void
     16             {
+    17   145x          if ($waiter->slot >= 0) {
+    18     2x              $this->removeAt($waiter->slot);
     19                 }
     20
+    21   145x          $waiter->due = $due;
+    22   145x          $waiter->order = $this->counter++;
+    23   145x          $this->siftUp($this->size++, $waiter);
     24             }
     25
+    26   103x      public function clear(Waiter $waiter): void
     27             {
+    28   103x          if ($waiter->slot >= 0) {
+    29   103x              $this->removeAt($waiter->slot);
     30                 }
     31             }
     32
+    33   121x      public function due(): ?int
     34             {
+    35   121x          return $this->size === 0 ? null : $this->heap[0]->due;
     36             }
     37
+    38   124x      public function take(int $now): ?Waiter
     39             {
+    40   124x          if ($this->size === 0) {
+    41    68x              return null;
     42                 }
     43
+    44   124x          $top = $this->heap[0];
     45
+    46   124x          if ($top->due > $now) {
+    47   114x              return null;
     48                 }
     49
+    50    99x          $this->removeAt(0);
     51
+    52    99x          return $top;
     53             }
     54
+    55   210x      public function count(): int
     56             {
+    57   210x          return $this->size;
     58             }
     59
+    60   145x      private function removeAt(int $index): void
     61             {
+    62   145x          $removed = $this->heap[$index];
+    63   145x          $removed->slot = -1;
+    64   145x          $last = $this->heap[--$this->size];
+    65   145x          unset($this->heap[$this->size]);
     66
+    67   145x          if ($index === $this->size) {
+    68   145x              return;
     69                 }
     70
+    71    64x          if ($this->siftUp($index, $last) === $index) {
+    72    64x              $this->siftDown($index, $last);
     73                 }
     74             }
     75
+    76   145x      private function siftUp(int $index, Waiter $waiter): int
     77             {
+    78   145x          $due = $waiter->due;
+    79   145x          $order = $waiter->order;
     80
+    81   145x          while ($index > 0) {
+    82    68x              $parentIndex = ($index - 1) >> 1;
+    83    68x              $parent = $this->heap[$parentIndex];
     84
+    85    68x              if ($parent->due < $due || ($parent->due === $due && $parent->order < $order)) {
+    86    50x                  break;
     87                     }
     88
+    89    32x              $this->heap[$index] = $parent;
+    90    32x              $parent->slot = $index;
+    91    32x              $index = $parentIndex;
     92                 }
     93
+    94   145x          $this->heap[$index] = $waiter;
+    95   145x          $waiter->slot = $index;
     96
+    97   145x          return $index;
     98             }
     99
+   100    64x      private function siftDown(int $index, Waiter $waiter): void
    101             {
+   102    64x          $due = $waiter->due;
+   103    64x          $order = $waiter->order;
+   104    64x          $size = $this->size;
    105
+   106    64x          while (($child = ($index << 1) + 1) < $size) {
+   107    19x              $candidate = $this->heap[$child];
+   108    19x              $right = $child + 1;
    109
+   110    19x              if ($right < $size) {
+   111     5x                  $other = $this->heap[$right];
    112
+   113     5x                  if ($other->due < $candidate->due || ($other->due === $candidate->due && $other->order < $candidate->order)) {
+   114     5x                      $child = $right;
+   115     5x                      $candidate = $other;
    116                         }
    117                     }
    118
+   119    19x              if ($due < $candidate->due || ($due === $candidate->due && $order < $candidate->order)) {
+   120     8x                  break;
    121                     }
    122
+   123    14x              $this->heap[$index] = $candidate;
+   124    14x              $candidate->slot = $index;
+   125    14x              $index = $child;
    126                 }
    127
+   128    64x          $this->heap[$index] = $waiter;
+   129    64x          $waiter->slot = $index;
    130             }
    131         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
