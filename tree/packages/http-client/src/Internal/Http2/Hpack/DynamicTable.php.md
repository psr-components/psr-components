[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Http2](../README.md) / [Hpack](README.md) / `DynamicTable.php`

# `packages/http-client/src/Internal/Http2/Hpack/DynamicTable.php`

**100.0%** of lines covered: 36 of 36.

[View on GitHub](https://github.com/psr-components/psr-components/blob/f73f301c6a9165a9123556eea4ac1898936cfd70/packages/http-client/src/Internal/Http2/Hpack/DynamicTable.php) at `f73f301`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-23 | no change | 100.0% | [#67 perf\(http-client\): find HPACK dynamic table entries through an index](https://github.com/psr-components/psr-components/pull/67) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Http2\Hpack;
      6
      7         /**
      8          * @internal
      9          */
     10         final class DynamicTable
     11         {
     12             /** @var array<int, array{string, string}> */
     13             private array $entries = [];
     14
     15             private int $size = 0;
     16
     17             private int $oldest = 0;
     18
     19             private int $next = 0;
     20
     21             private bool $indexed = false;
     22
     23             /** @var array<string, int> */
     24             private array $names = [];
     25
     26             /** @var array<string, int> */
     27             private array $pairs = [];
     28
+    29   284x      public function __construct(private int $capacity) {}
     30
+    31   253x      public function add(string $name, string $value): void
     32             {
+    33   253x          $id = $this->next++;
+    34   253x          $this->entries[$id] = [$name, $value];
+    35   253x          $this->size += strlen($name) + strlen($value) + 32;
     36
+    37   253x          if ($this->indexed) {
+    38   249x              $this->names[$name] = $id;
+    39   249x              $this->pairs[self::pair($name, $value)] = $id;
     40                 }
     41
+    42   253x          $this->evict();
     43             }
     44
+    45     5x      public function resize(int $capacity): void
     46             {
+    47     5x          $this->capacity = $capacity;
+    48     5x          $this->evict();
     49             }
     50
     51             /** @return array{string, string}|null */
+    52    17x      public function get(int $index): ?array
     53             {
+    54    17x          return $this->entries[$this->next - $index] ?? null;
     55             }
     56
+    57     4x      public function count(): int
     58             {
+    59     4x          return count($this->entries);
     60             }
     61
     62             /** @return array{int, bool} */
+    63   251x      public function find(string $name, string $value): array
     64             {
+    65   251x          if (!$this->indexed) {
+    66   251x              foreach ($this->entries as $id => [$entryName, $entryValue]) {
+    67     4x                  $this->names[$entryName] = $id;
+    68     4x                  $this->pairs[self::pair($entryName, $entryValue)] = $id;
     69                     }
     70
+    71   251x              $this->indexed = true;
     72                 }
     73
+    74   251x          $id = $this->pairs[self::pair($name, $value)] ?? null;
     75
+    76   251x          if ($id !== null) {
+    77    68x              return [$this->next - $id, true];
     78                 }
     79
+    80   251x          $id = $this->names[$name] ?? null;
     81
+    82   251x          return [$id === null ? 0 : $this->next - $id, false];
     83             }
     84
     85             /** @return list<array{string, string}> */
+    86     2x      public function entries(): array
     87             {
+    88     2x          return array_reverse(array_values($this->entries));
     89             }
     90
+    91     1x      public function size(): int
     92             {
+    93     1x          return $this->size;
     94             }
     95
+    96   251x      private static function pair(string $name, string $value): string
     97             {
+    98   251x          return strlen($name) . ':' . $name . $value;
     99             }
    100
+   101   253x      private function evict(): void
    102             {
+   103   253x          while ($this->size > $this->capacity && isset($this->entries[$this->oldest])) {
+   104     9x              [$name, $value] = $this->entries[$this->oldest];
+   105     9x              unset($this->entries[$this->oldest]);
+   106     9x              $this->size -= strlen($name) + strlen($value) + 32;
    107
+   108     9x              if ($this->indexed) {
+   109     8x                  $pair = self::pair($name, $value);
    110
+   111     8x                  if (($this->names[$name] ?? null) === $this->oldest) {
+   112     7x                      unset($this->names[$name]);
    113                         }
    114
+   115     8x                  if (($this->pairs[$pair] ?? null) === $this->oldest) {
+   116     8x                      unset($this->pairs[$pair]);
    117                         }
    118                     }
    119
+   120     9x              ++$this->oldest;
    121                 }
    122             }
    123         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
