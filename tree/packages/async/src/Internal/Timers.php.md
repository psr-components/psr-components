[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Timers.php`

# `packages/async/src/Internal/Timers.php`

**100.0%** of lines covered: 67 of 67.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/async/src/Internal/Timers.php) at `b4c370c`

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
+    15  3069x      public function set(Waiter $waiter, int $due): void
     16             {
+    17  3069x          if ($waiter->slot >= 0) {
+    18     2x              $this->removeAt($waiter->slot);
     19                 }
     20
+    21  3069x          $waiter->due = $due;
+    22  3069x          $waiter->order = $this->counter++;
     23
+    24  3069x          if ($this->size === 0) {
+    25  3069x              $this->heap[0] = $waiter;
+    26  3069x              $waiter->slot = 0;
+    27  3069x              $this->size = 1;
     28
+    29  3069x              return;
     30                 }
     31
+    32  1461x          $this->siftUp($this->size++, $waiter);
     33             }
     34
+    35  2904x      public function clear(Waiter $waiter): void
     36             {
+    37  2904x          $slot = $waiter->slot;
     38
+    39  2904x          if ($slot < 0) {
+    40     1x              return;
     41                 }
     42
+    43  2904x          if ($slot === $this->size - 1) {
+    44  2902x              $waiter->slot = -1;
+    45  2902x              unset($this->heap[--$this->size]);
     46
+    47  2902x              return;
     48                 }
     49
+    50  1137x          $this->removeAt($slot);
     51             }
     52
+    53     4x      public function holds(Waiter $waiter): bool
     54             {
+    55     4x          return $waiter->slot >= 0 && $waiter->slot < $this->size && $this->heap[$waiter->slot] === $waiter;
     56             }
     57
+    58  3188x      public function due(): ?int
     59             {
+    60  3188x          return $this->size === 0 ? null : $this->heap[0]->due;
     61             }
     62
+    63  1188x      public function take(int $now): ?Waiter
     64             {
+    65  1188x          if ($this->size === 0) {
+    66   665x              return null;
     67                 }
     68
+    69  1188x          $top = $this->heap[0];
     70
+    71  1188x          if ($top->due > $now) {
+    72   701x              return null;
     73                 }
     74
+    75  1188x          $this->removeAt(0);
     76
+    77  1188x          return $top;
     78             }
     79
+    80    23x      public function count(): int
     81             {
+    82    23x          return $this->size;
     83             }
     84
+    85  1851x      private function removeAt(int $index): void
     86             {
+    87  1851x          $removed = $this->heap[$index];
+    88  1851x          $removed->slot = -1;
+    89  1851x          $last = $this->heap[--$this->size];
+    90  1851x          unset($this->heap[$this->size]);
     91
+    92  1851x          if ($index === $this->size) {
+    93   647x              return;
     94                 }
     95
+    96  1423x          if ($this->siftUp($index, $last) === $index) {
+    97  1423x              $this->siftDown($index, $last);
     98                 }
     99             }
    100
+   101  1461x      private function siftUp(int $index, Waiter $waiter): int
    102             {
+   103  1461x          $due = $waiter->due;
+   104  1461x          $order = $waiter->order;
    105
+   106  1461x          while ($index > 0) {
+   107  1461x              $parentIndex = ($index - 1) >> 1;
+   108  1461x              $parent = $this->heap[$parentIndex];
    109
+   110  1461x              if ($parent->due < $due || ($parent->due === $due && $parent->order < $order)) {
+   111   837x                  break;
    112                     }
    113
+   114  1292x              $this->heap[$index] = $parent;
+   115  1292x              $parent->slot = $index;
+   116  1292x              $index = $parentIndex;
    117                 }
    118
+   119  1461x          $this->heap[$index] = $waiter;
+   120  1461x          $waiter->slot = $index;
    121
+   122  1461x          return $index;
    123             }
    124
+   125  1423x      private function siftDown(int $index, Waiter $waiter): void
    126             {
+   127  1423x          $due = $waiter->due;
+   128  1423x          $order = $waiter->order;
+   129  1423x          $size = $this->size;
    130
+   131  1423x          while (($child = ($index << 1) + 1) < $size) {
+   132   567x              $candidate = $this->heap[$child];
+   133   567x              $right = $child + 1;
    134
+   135   567x              if ($right < $size) {
+   136   117x                  $other = $this->heap[$right];
    137
+   138   117x                  if ($other->due < $candidate->due || ($other->due === $candidate->due && $other->order < $candidate->order)) {
+   139    70x                      $child = $right;
+   140    70x                      $candidate = $other;
    141                         }
    142                     }
    143
+   144   567x              if ($due < $candidate->due || ($due === $candidate->due && $order < $candidate->order)) {
+   145   489x                  break;
    146                     }
    147
+   148   179x              $this->heap[$index] = $candidate;
+   149   179x              $candidate->slot = $index;
+   150   179x              $index = $child;
    151                 }
    152
+   153  1423x          $this->heap[$index] = $waiter;
+   154  1423x          $waiter->slot = $index;
    155             }
    156         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
