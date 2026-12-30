[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Timers.php`

# `packages/async/src/Internal/Timers.php`

**100.0%** of lines covered: 67 of 67.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/async/src/Internal/Timers.php) at `ffb040d`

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
+    15  2519x      public function set(Waiter $waiter, int $due): void
     16             {
+    17  2519x          if ($waiter->slot >= 0) {
+    18     2x              $this->removeAt($waiter->slot);
     19                 }
     20
+    21  2519x          $waiter->due = $due;
+    22  2519x          $waiter->order = $this->counter++;
     23
+    24  2519x          if ($this->size === 0) {
+    25  2519x              $this->heap[0] = $waiter;
+    26  2519x              $waiter->slot = 0;
+    27  2519x              $this->size = 1;
     28
+    29  2519x              return;
     30                 }
     31
+    32  1194x          $this->siftUp($this->size++, $waiter);
     33             }
     34
+    35  2397x      public function clear(Waiter $waiter): void
     36             {
+    37  2397x          $slot = $waiter->slot;
     38
+    39  2397x          if ($slot < 0) {
+    40     1x              return;
     41                 }
     42
+    43  2397x          if ($slot === $this->size - 1) {
+    44  2395x              $waiter->slot = -1;
+    45  2395x              unset($this->heap[--$this->size]);
     46
+    47  2395x              return;
     48                 }
     49
+    50   959x          $this->removeAt($slot);
     51             }
     52
+    53     4x      public function holds(Waiter $waiter): bool
     54             {
+    55     4x          return $waiter->slot >= 0 && $waiter->slot < $this->size && $this->heap[$waiter->slot] === $waiter;
     56             }
     57
+    58  2637x      public function due(): ?int
     59             {
+    60  2637x          return $this->size === 0 ? null : $this->heap[0]->due;
     61             }
     62
+    63   837x      public function take(int $now): ?Waiter
     64             {
+    65   837x          if ($this->size === 0) {
+    66   453x              return null;
     67                 }
     68
+    69   837x          $top = $this->heap[0];
     70
+    71   837x          if ($top->due > $now) {
+    72   527x              return null;
     73                 }
     74
+    75   837x          $this->removeAt(0);
     76
+    77   837x          return $top;
     78             }
     79
+    80    23x      public function count(): int
     81             {
+    82    23x          return $this->size;
     83             }
     84
+    85  1443x      private function removeAt(int $index): void
     86             {
+    87  1443x          $removed = $this->heap[$index];
+    88  1443x          $removed->slot = -1;
+    89  1443x          $last = $this->heap[--$this->size];
+    90  1443x          unset($this->heap[$this->size]);
     91
+    92  1443x          if ($index === $this->size) {
+    93   439x              return;
     94                 }
     95
+    96  1162x          if ($this->siftUp($index, $last) === $index) {
+    97  1162x              $this->siftDown($index, $last);
     98                 }
     99             }
    100
+   101  1194x      private function siftUp(int $index, Waiter $waiter): int
    102             {
+   103  1194x          $due = $waiter->due;
+   104  1194x          $order = $waiter->order;
    105
+   106  1194x          while ($index > 0) {
+   107  1194x              $parentIndex = ($index - 1) >> 1;
+   108  1194x              $parent = $this->heap[$parentIndex];
    109
+   110  1194x              if ($parent->due < $due || ($parent->due === $due && $parent->order < $order)) {
+   111   706x                  break;
    112                     }
    113
+   114  1044x              $this->heap[$index] = $parent;
+   115  1044x              $parent->slot = $index;
+   116  1044x              $index = $parentIndex;
    117                 }
    118
+   119  1194x          $this->heap[$index] = $waiter;
+   120  1194x          $waiter->slot = $index;
    121
+   122  1194x          return $index;
    123             }
    124
+   125  1162x      private function siftDown(int $index, Waiter $waiter): void
    126             {
+   127  1162x          $due = $waiter->due;
+   128  1162x          $order = $waiter->order;
+   129  1162x          $size = $this->size;
    130
+   131  1162x          while (($child = ($index << 1) + 1) < $size) {
+   132   495x              $candidate = $this->heap[$child];
+   133   495x              $right = $child + 1;
    134
+   135   495x              if ($right < $size) {
+   136   108x                  $other = $this->heap[$right];
    137
+   138   108x                  if ($other->due < $candidate->due || ($other->due === $candidate->due && $other->order < $candidate->order)) {
+   139    69x                      $child = $right;
+   140    69x                      $candidate = $other;
    141                         }
    142                     }
    143
+   144   495x              if ($due < $candidate->due || ($due === $candidate->due && $order < $candidate->order)) {
+   145   426x                  break;
    146                     }
    147
+   148   165x              $this->heap[$index] = $candidate;
+   149   165x              $candidate->slot = $index;
+   150   165x              $index = $child;
    151                 }
    152
+   153  1162x          $this->heap[$index] = $waiter;
+   154  1162x          $waiter->slot = $index;
    155             }
    156         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
