[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Timers.php`

# `packages/async/src/Internal/Timers.php`

**100.0%** of lines covered: 67 of 67.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/async/src/Internal/Timers.php) at `7d2aeea`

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
+    15  2881x      public function set(Waiter $waiter, int $due): void
     16             {
+    17  2881x          if ($waiter->slot >= 0) {
+    18     2x              $this->removeAt($waiter->slot);
     19                 }
     20
+    21  2881x          $waiter->due = $due;
+    22  2881x          $waiter->order = $this->counter++;
     23
+    24  2881x          if ($this->size === 0) {
+    25  2881x              $this->heap[0] = $waiter;
+    26  2881x              $waiter->slot = 0;
+    27  2881x              $this->size = 1;
     28
+    29  2881x              return;
     30                 }
     31
+    32  1379x          $this->siftUp($this->size++, $waiter);
     33             }
     34
+    35  2738x      public function clear(Waiter $waiter): void
     36             {
+    37  2738x          $slot = $waiter->slot;
     38
+    39  2738x          if ($slot < 0) {
+    40     1x              return;
     41                 }
     42
+    43  2738x          if ($slot === $this->size - 1) {
+    44  2736x              $waiter->slot = -1;
+    45  2736x              unset($this->heap[--$this->size]);
     46
+    47  2736x              return;
     48                 }
     49
+    50  1068x          $this->removeAt($slot);
     51             }
     52
+    53     4x      public function holds(Waiter $waiter): bool
     54             {
+    55     4x          return $waiter->slot >= 0 && $waiter->slot < $this->size && $this->heap[$waiter->slot] === $waiter;
     56             }
     57
+    58  2999x      public function due(): ?int
     59             {
+    60  2999x          return $this->size === 0 ? null : $this->heap[0]->due;
     61             }
     62
+    63  1124x      public function take(int $now): ?Waiter
     64             {
+    65  1124x          if ($this->size === 0) {
+    66   635x              return null;
     67                 }
     68
+    69  1124x          $top = $this->heap[0];
     70
+    71  1124x          if ($top->due > $now) {
+    72   667x              return null;
     73                 }
     74
+    75  1124x          $this->removeAt(0);
     76
+    77  1124x          return $top;
     78             }
     79
+    80    23x      public function count(): int
     81             {
+    82    23x          return $this->size;
     83             }
     84
+    85  1746x      private function removeAt(int $index): void
     86             {
+    87  1746x          $removed = $this->heap[$index];
+    88  1746x          $removed->slot = -1;
+    89  1746x          $last = $this->heap[--$this->size];
+    90  1746x          unset($this->heap[$this->size]);
     91
+    92  1746x          if ($index === $this->size) {
+    93   617x              return;
     94                 }
     95
+    96  1345x          if ($this->siftUp($index, $last) === $index) {
+    97  1345x              $this->siftDown($index, $last);
     98                 }
     99             }
    100
+   101  1379x      private function siftUp(int $index, Waiter $waiter): int
    102             {
+   103  1379x          $due = $waiter->due;
+   104  1379x          $order = $waiter->order;
    105
+   106  1379x          while ($index > 0) {
+   107  1379x              $parentIndex = ($index - 1) >> 1;
+   108  1379x              $parent = $this->heap[$parentIndex];
    109
+   110  1379x              if ($parent->due < $due || ($parent->due === $due && $parent->order < $order)) {
+   111   819x                  break;
    112                     }
    113
+   114  1213x              $this->heap[$index] = $parent;
+   115  1213x              $parent->slot = $index;
+   116  1213x              $index = $parentIndex;
    117                 }
    118
+   119  1379x          $this->heap[$index] = $waiter;
+   120  1379x          $waiter->slot = $index;
    121
+   122  1379x          return $index;
    123             }
    124
+   125  1345x      private function siftDown(int $index, Waiter $waiter): void
    126             {
+   127  1345x          $due = $waiter->due;
+   128  1345x          $order = $waiter->order;
+   129  1345x          $size = $this->size;
    130
+   131  1345x          while (($child = ($index << 1) + 1) < $size) {
+   132   547x              $candidate = $this->heap[$child];
+   133   547x              $right = $child + 1;
    134
+   135   547x              if ($right < $size) {
+   136   116x                  $other = $this->heap[$right];
    137
+   138   116x                  if ($other->due < $candidate->due || ($other->due === $candidate->due && $other->order < $candidate->order)) {
+   139    69x                      $child = $right;
+   140    69x                      $candidate = $other;
    141                         }
    142                     }
    143
+   144   547x              if ($due < $candidate->due || ($due === $candidate->due && $order < $candidate->order)) {
+   145   470x                  break;
    146                     }
    147
+   148   179x              $this->heap[$index] = $candidate;
+   149   179x              $candidate->slot = $index;
+   150   179x              $index = $child;
    151                 }
    152
+   153  1345x          $this->heap[$index] = $waiter;
+   154  1345x          $waiter->slot = $index;
    155             }
    156         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
