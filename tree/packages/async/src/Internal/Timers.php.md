[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Timers.php`

# `packages/async/src/Internal/Timers.php`

**100.0%** of lines covered: 67 of 67.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c86345e0c1db9c3e4799c3edba13649fc3b8766c/packages/async/src/Internal/Timers.php) at `c86345e`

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
+    15  1801x      public function set(Waiter $waiter, int $due): void
     16             {
+    17  1801x          if ($waiter->slot >= 0) {
+    18     2x              $this->removeAt($waiter->slot);
     19                 }
     20
+    21  1801x          $waiter->due = $due;
+    22  1801x          $waiter->order = $this->counter++;
     23
+    24  1801x          if ($this->size === 0) {
+    25  1801x              $this->heap[0] = $waiter;
+    26  1801x              $waiter->slot = 0;
+    27  1801x              $this->size = 1;
     28
+    29  1801x              return;
     30                 }
     31
+    32   560x          $this->siftUp($this->size++, $waiter);
     33             }
     34
+    35  1682x      public function clear(Waiter $waiter): void
     36             {
+    37  1682x          $slot = $waiter->slot;
     38
+    39  1682x          if ($slot < 0) {
+    40     1x              return;
     41                 }
     42
+    43  1682x          if ($slot === $this->size - 1) {
+    44  1680x              $waiter->slot = -1;
+    45  1680x              unset($this->heap[--$this->size]);
     46
+    47  1680x              return;
     48                 }
     49
+    50   362x          $this->removeAt($slot);
     51             }
     52
+    53     4x      public function holds(Waiter $waiter): bool
     54             {
+    55     4x          return $waiter->slot >= 0 && $waiter->slot < $this->size && $this->heap[$waiter->slot] === $waiter;
     56             }
     57
+    58  1917x      public function due(): ?int
     59             {
+    60  1917x          return $this->size === 0 ? null : $this->heap[0]->due;
     61             }
     62
+    63   703x      public function take(int $now): ?Waiter
     64             {
+    65   703x          if ($this->size === 0) {
+    66   453x              return null;
     67                 }
     68
+    69   703x          $top = $this->heap[0];
     70
+    71   703x          if ($top->due > $now) {
+    72   393x              return null;
     73                 }
     74
+    75   703x          $this->removeAt(0);
     76
+    77   703x          return $top;
     78             }
     79
+    80    23x      public function count(): int
     81             {
+    82    23x          return $this->size;
     83             }
     84
+    85   812x      private function removeAt(int $index): void
     86             {
+    87   812x          $removed = $this->heap[$index];
+    88   812x          $removed->slot = -1;
+    89   812x          $last = $this->heap[--$this->size];
+    90   812x          unset($this->heap[$this->size]);
     91
+    92   812x          if ($index === $this->size) {
+    93   439x              return;
     94                 }
     95
+    96   532x          if ($this->siftUp($index, $last) === $index) {
+    97   532x              $this->siftDown($index, $last);
     98                 }
     99             }
    100
+   101   560x      private function siftUp(int $index, Waiter $waiter): int
    102             {
+   103   560x          $due = $waiter->due;
+   104   560x          $order = $waiter->order;
    105
+   106   560x          while ($index > 0) {
+   107   560x              $parentIndex = ($index - 1) >> 1;
+   108   560x              $parent = $this->heap[$parentIndex];
    109
+   110   560x              if ($parent->due < $due || ($parent->due === $due && $parent->order < $order)) {
+   111   370x                  break;
    112                     }
    113
+   114   420x              $this->heap[$index] = $parent;
+   115   420x              $parent->slot = $index;
+   116   420x              $index = $parentIndex;
    117                 }
    118
+   119   560x          $this->heap[$index] = $waiter;
+   120   560x          $waiter->slot = $index;
    121
+   122   560x          return $index;
    123             }
    124
+   125   532x      private function siftDown(int $index, Waiter $waiter): void
    126             {
+   127   532x          $due = $waiter->due;
+   128   532x          $order = $waiter->order;
+   129   532x          $size = $this->size;
    130
+   131   532x          while (($child = ($index << 1) + 1) < $size) {
+   132   170x              $candidate = $this->heap[$child];
+   133   170x              $right = $child + 1;
    134
+   135   170x              if ($right < $size) {
+   136    58x                  $other = $this->heap[$right];
    137
+   138    58x                  if ($other->due < $candidate->due || ($other->due === $candidate->due && $other->order < $candidate->order)) {
+   139    43x                      $child = $right;
+   140    43x                      $candidate = $other;
    141                         }
    142                     }
    143
+   144   170x              if ($due < $candidate->due || ($due === $candidate->due && $order < $candidate->order)) {
+   145   126x                  break;
    146                     }
    147
+   148   108x              $this->heap[$index] = $candidate;
+   149   108x              $candidate->slot = $index;
+   150   108x              $index = $child;
    151                 }
    152
+   153   532x          $this->heap[$index] = $waiter;
+   154   532x          $waiter->slot = $index;
    155             }
    156         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
