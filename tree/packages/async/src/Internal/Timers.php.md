[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Timers.php`

# `packages/async/src/Internal/Timers.php`

**100.0%** of lines covered: 67 of 67.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/packages/async/src/Internal/Timers.php) at `4bbf6c8`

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
+    15  1200x      public function set(Waiter $waiter, int $due): void
     16             {
+    17  1200x          if ($waiter->slot >= 0) {
+    18     2x              $this->removeAt($waiter->slot);
     19                 }
     20
+    21  1200x          $waiter->due = $due;
+    22  1200x          $waiter->order = $this->counter++;
     23
+    24  1200x          if ($this->size === 0) {
+    25  1200x              $this->heap[0] = $waiter;
+    26  1200x              $waiter->slot = 0;
+    27  1200x              $this->size = 1;
     28
+    29  1200x              return;
     30                 }
     31
+    32   319x          $this->siftUp($this->size++, $waiter);
     33             }
     34
+    35  1115x      public function clear(Waiter $waiter): void
     36             {
+    37  1115x          $slot = $waiter->slot;
     38
+    39  1115x          if ($slot < 0) {
+    40     1x              return;
     41                 }
     42
+    43  1115x          if ($slot === $this->size - 1) {
+    44  1113x              $waiter->slot = -1;
+    45  1113x              unset($this->heap[--$this->size]);
     46
+    47  1113x              return;
     48                 }
     49
+    50   163x          $this->removeAt($slot);
     51             }
     52
+    53     3x      public function holds(Waiter $waiter): bool
     54             {
+    55     3x          return $waiter->slot >= 0 && $waiter->slot < $this->size && $this->heap[$waiter->slot] === $waiter;
     56             }
     57
+    58  1316x      public function due(): ?int
     59             {
+    60  1316x          return $this->size === 0 ? null : $this->heap[0]->due;
     61             }
     62
+    63   352x      public function take(int $now): ?Waiter
     64             {
+    65   352x          if ($this->size === 0) {
+    66   234x              return null;
     67                 }
     68
+    69   352x          $top = $this->heap[0];
     70
+    71   352x          if ($top->due > $now) {
+    72   199x              return null;
     73                 }
     74
+    75   352x          $this->removeAt(0);
     76
+    77   352x          return $top;
     78             }
     79
+    80    21x      public function count(): int
     81             {
+    82    21x          return $this->size;
     83             }
     84
+    85   418x      private function removeAt(int $index): void
     86             {
+    87   418x          $removed = $this->heap[$index];
+    88   418x          $removed->slot = -1;
+    89   418x          $last = $this->heap[--$this->size];
+    90   418x          unset($this->heap[$this->size]);
     91
+    92   418x          if ($index === $this->size) {
+    93   220x              return;
     94                 }
     95
+    96   295x          if ($this->siftUp($index, $last) === $index) {
+    97   295x              $this->siftDown($index, $last);
     98                 }
     99             }
    100
+   101   319x      private function siftUp(int $index, Waiter $waiter): int
    102             {
+   103   319x          $due = $waiter->due;
+   104   319x          $order = $waiter->order;
    105
+   106   319x          while ($index > 0) {
+   107   319x              $parentIndex = ($index - 1) >> 1;
+   108   319x              $parent = $this->heap[$parentIndex];
    109
+   110   319x              if ($parent->due < $due || ($parent->due === $due && $parent->order < $order)) {
+   111   263x                  break;
    112                     }
    113
+   114   185x              $this->heap[$index] = $parent;
+   115   185x              $parent->slot = $index;
+   116   185x              $index = $parentIndex;
    117                 }
    118
+   119   319x          $this->heap[$index] = $waiter;
+   120   319x          $waiter->slot = $index;
    121
+   122   319x          return $index;
    123             }
    124
+   125   295x      private function siftDown(int $index, Waiter $waiter): void
    126             {
+   127   295x          $due = $waiter->due;
+   128   295x          $order = $waiter->order;
+   129   295x          $size = $this->size;
    130
+   131   295x          while (($child = ($index << 1) + 1) < $size) {
+   132    89x              $candidate = $this->heap[$child];
+   133    89x              $right = $child + 1;
    134
+   135    89x              if ($right < $size) {
+   136    38x                  $other = $this->heap[$right];
    137
+   138    38x                  if ($other->due < $candidate->due || ($other->due === $candidate->due && $other->order < $candidate->order)) {
+   139    29x                      $child = $right;
+   140    29x                      $candidate = $other;
    141                         }
    142                     }
    143
+   144    89x              if ($due < $candidate->due || ($due === $candidate->due && $order < $candidate->order)) {
+   145    53x                  break;
    146                     }
    147
+   148    80x              $this->heap[$index] = $candidate;
+   149    80x              $candidate->slot = $index;
+   150    80x              $index = $child;
    151                 }
    152
+   153   295x          $this->heap[$index] = $waiter;
+   154   295x          $waiter->slot = $index;
    155             }
    156         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
