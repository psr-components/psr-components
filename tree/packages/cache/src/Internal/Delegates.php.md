[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [cache](../../README.md) / [src](../README.md) / [Internal](README.md) / `Delegates.php`

# `packages/cache/src/Internal/Delegates.php`

**100.0%** of lines covered: 15 of 15.

[View on GitHub](https://github.com/psr-components/psr-components/blob/d2f0bda566c09fb0f125d1bb2d480a216a6ca0da/packages/cache/src/Internal/Delegates.php) at `d2f0bda`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-24 | no change | 100.0% | [#73 perf\(simple-cache\): hand setMultiple\(\) to a Cache pool as one batch](https://github.com/psr-components/psr-components/pull/73) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Cache\Internal;
      6
      7         use Closure;
      8         use DateInterval;
      9         use Override;
     10         use Psr\Cache\CacheItemInterface;
     11         use PsrComponents\Cache\CacheItem;
     12
     13         /**
     14          * @internal
     15          */
     16         trait Delegates
     17         {
     18             private readonly Core $core;
     19
     20             #[Override]
+    21   536x      public function getItem(string $key): CacheItem
     22             {
+    23   536x          return $this->core->getItem($key);
     24             }
     25
     26             /**
     27              * @param array<array-key, string> $keys
     28              * @return iterable<string, CacheItem>
     29              */
     30             #[Override]
+    31   123x      public function getItems(array $keys = []): iterable
     32             {
+    33   123x          return $this->core->getItems($keys);
     34             }
     35
     36             #[Override]
+    37   270x      public function hasItem(string $key): bool
     38             {
+    39   270x          return $this->core->hasItem($key);
     40             }
     41
     42             #[Override]
+    43  1576x      public function clear(): bool
     44             {
+    45  1576x          return $this->core->clear();
     46             }
     47
     48             #[Override]
+    49    95x      public function deleteItem(string $key): bool
     50             {
+    51    95x          return $this->core->deleteItem($key);
     52             }
     53
     54             /**
     55              * @param array<array-key, string> $keys
     56              */
     57             #[Override]
+    58   114x      public function deleteItems(array $keys): bool
     59             {
+    60   114x          return $this->core->deleteItems($keys);
     61             }
     62
     63             #[Override]
+    64   313x      public function save(CacheItemInterface $item): bool
     65             {
+    66   313x          return $this->core->save($item);
     67             }
     68
     69             #[Override]
+    70   162x      public function saveDeferred(CacheItemInterface $item): bool
     71             {
+    72   162x          return $this->core->saveDeferred($item);
     73             }
     74
     75             #[Override]
+    76    72x      public function commit(): bool
     77             {
+    78    72x          return $this->core->commit();
     79             }
     80
     81             #[Override]
+    82    20x      public function get(string $key, Closure $compute, float $beta = 1.0): mixed
     83             {
+    84    20x          return $this->core->get($key, $compute, $beta);
     85             }
     86
     87             #[Override]
+    88   197x      public function fetch(string $key, mixed $default = null): mixed
     89             {
+    90   197x          return $this->core->fetch($key, $default);
     91             }
     92
     93             /**
     94              * @param array<array-key, string> $keys
     95              * @return iterable<string, mixed>
     96              */
     97             #[Override]
+    98    81x      public function fetchMany(array $keys, mixed $default = null): iterable
     99             {
+   100    81x          return $this->core->fetchMany($keys, $default);
    101             }
    102
    103             #[Override]
+   104   221x      public function put(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    105             {
+   106   221x          return $this->core->put($key, $value, $ttl);
    107             }
    108
    109             /**
    110              * @param array<array-key, mixed> $values
    111              */
    112             #[Override]
+   113   119x      public function putMany(array $values, int|DateInterval|null $ttl = null): bool
    114             {
+   115   119x          return $this->core->putMany($values, $ttl);
    116             }
    117
    118             #[Override]
+   119    80x      public function invalidateTags(string ...$tags): bool
    120             {
+   121    80x          return $this->core->invalidateTags(...$tags);
    122             }
    123         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
