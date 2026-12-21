[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [cache](../../README.md) / [src](../README.md) / [Internal](README.md) / `MemoryStore.php`

# `packages/cache/src/Internal/MemoryStore.php`

**100.0%** of lines covered: 48 of 48.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/cache/src/Internal/MemoryStore.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Cache\Internal;
      6
      7         use Override;
      8
      9         /**
     10          * @internal
     11          * @psalm-import-type Entry from Store
     12          */
     13         final class MemoryStore implements Store
     14         {
     15             /** @var array<array-key, Entry> */
     16             private array $items = [];
     17
     18             /** @var array<array-key, int> */
     19             private array $counters = [];
     20
     21             private int $sweepAt = 64;
     22
     23             private ?string $last = null;
     24
+    25   978x      public function __construct(private readonly ?int $maxItems = null) {}
     26
     27             #[Override]
+    28     8x      public function scope(): string
     29             {
+    30     8x          return 'memory:' . spl_object_id($this);
     31             }
     32
     33             #[Override]
+    34   382x      public function one(string $key): array|int|null
     35             {
+    36   382x          $entry = $this->items[$key] ?? null;
     37
+    38   382x          if ($entry === null) {
+    39   304x              return $this->counters[$key] ?? null;
     40                 }
     41
+    42   237x          if ($this->maxItems !== null && $this->last !== $key) {
+    43    21x              unset($this->items[$key]);
+    44    21x              $this->items[$key] = $entry;
+    45    21x              $this->last = $key;
     46                 }
     47
+    48   237x          return $entry;
     49             }
     50
     51             #[Override]
+    52   108x      public function fetch(array $keys): array
     53             {
+    54   108x          $found = [];
     55
+    56   108x          foreach ($keys as $key) {
+    57   108x              $entry = $this->items[$key] ?? null;
     58
+    59   108x              if ($entry === null) {
+    60    84x                  if (isset($this->counters[$key])) {
+    61    19x                      $found[$key] = $this->counters[$key];
     62                         }
     63
+    64    84x                  continue;
     65                     }
     66
+    67    40x              $found[$key] = $entry;
     68
+    69    40x              if ($this->maxItems !== null) {
+    70    22x                  unset($this->items[$key]);
+    71    22x                  $this->items[$key] = $entry;
+    72    22x                  $this->last = $key;
     73                     }
     74                 }
     75
+    76   108x          return $found;
     77             }
     78
     79             #[Override]
+    80   341x      public function store(array $entries, float $now): bool
     81             {
+    82   341x          foreach ($entries as $key => $entry) {
+    83   341x              unset($this->items[$key]);
+    84   341x              $this->items[$key] = $entry;
+    85   341x              $this->last = (string) $key;
     86                 }
     87
+    88   341x          while ($this->maxItems !== null && count($this->items) > $this->maxItems) {
+    89     5x              unset($this->items[(string) array_key_first($this->items)]);
     90                 }
     91
+    92   341x          if (count($this->items) > $this->sweepAt) {
+    93     4x              $this->items = array_filter($this->items, static fn(array $entry): bool => ($entry[2] ?? null) === null || $entry[2] > $now);
+    94     4x              $this->sweepAt = max(64, 2 * count($this->items));
     95                 }
     96
+    97   341x          return true;
     98             }
     99
    100             #[Override]
+   101    69x      public function delete(array $keys): bool
    102             {
+   103    69x          foreach ($keys as $key) {
+   104    69x              unset($this->items[$key], $this->counters[$key]);
    105                 }
    106
+   107    69x          return true;
    108             }
    109
    110             #[Override]
+   111    59x      public function add(string $key, int $value): bool
    112             {
+   113    59x          if (isset($this->counters[$key])) {
+   114     1x              return false;
    115                 }
    116
+   117    59x          $this->counters[$key] = $value;
    118
+   119    59x          return true;
    120             }
    121
    122             #[Override]
+   123    42x      public function increment(string $key): ?int
    124             {
+   125    42x          if (!isset($this->counters[$key])) {
+   126     9x              return null;
    127                 }
    128
+   129    36x          return ++$this->counters[$key];
    130             }
    131
    132             #[Override]
+   133     8x      public function lock(string $key): bool
    134             {
+   135     8x          return true;
    136             }
    137
    138             #[Override]
+   139     8x      public function unlock(string $key): void {}
    140
    141             #[Override]
+   142   751x      public function clear(): bool
    143             {
+   144   751x          $this->items = [];
+   145   751x          $this->counters = [];
    146
+   147   751x          return true;
    148             }
    149         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
