[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [cache](../../README.md) / [src](../README.md) / [Internal](README.md) / `ApcuStore.php`

# `packages/cache/src/Internal/ApcuStore.php`

**100.0%** of lines covered: 63 of 63.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/cache/src/Internal/ApcuStore.php) at `dafbbc2`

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
      7         use APCUIterator;
      8         use Closure;
      9         use Override;
     10         use PsrComponents\Cache\Exceptions\ApcuUnavailable;
     11
     12         /**
     13          * @internal
     14          * @psalm-import-type Entry from Store
     15          */
     16         final class ApcuStore implements Store
     17         {
     18             private readonly string $prefix;
     19
     20             /** @var array<string, int> */
     21             private array $tokens = [];
     22
     23             /**
     24              * @param (Closure(): bool)|null $available
     25              * @throws ApcuUnavailable
     26              */
+    27   445x      public function __construct(private readonly string $namespace, private readonly float $lockTimeout, ?Closure $available = null)
     28             {
+    29   445x          $available ??= static fn(): bool => extension_loaded('apcu') && apcu_enabled();
     30
+    31   445x          if (!$available()) {
+    32     1x              throw new ApcuUnavailable(extension_loaded('apcu'));
     33                 }
     34
+    35   444x          $this->prefix = 'psrc:' . $namespace . ':';
     36             }
     37
     38             #[Override]
+    39     4x      public function scope(): string
     40             {
+    41     4x          return 'apcu:' . $this->namespace;
     42             }
     43
     44             #[Override]
+    45   180x      public function one(string $key): array|int|null
     46             {
+    47   180x          $value = apcu_fetch($this->prefix . $key);
     48
+    49   180x          return is_array($value) && array_is_list($value) && count($value) === 1 ? $value : self::decode($value);
     50             }
     51
     52             #[Override]
+    53    57x      public function fetch(array $keys): array
     54             {
+    55    57x          if (count($keys) === 1) {
+    56    50x              $value = $this->one($keys[0]);
     57
+    58    50x              return $value === null ? [] : [$keys[0] => $value];
     59                 }
     60
+    61    11x          $prefixed = array_map(fn(string $key): string => $this->prefix . $key, $keys);
+    62    11x          $values = apcu_fetch($prefixed);
+    63    11x          $found = [];
     64
+    65    11x          foreach ($keys as $index => $key) {
+    66    11x              $value = self::decode(is_array($values) ? $values[$prefixed[$index]] ?? null : null);
     67
+    68    11x              if ($value !== null) {
+    69    10x                  $found[$key] = $value;
     70                     }
     71                 }
     72
+    73    11x          return $found;
     74             }
     75
     76             #[Override]
+    77   133x      public function store(array $entries, float $now): bool
     78             {
+    79   133x          $groups = [];
     80
+    81   133x          foreach ($entries as $key => $entry) {
+    82   133x              $expiresAt = $entry[2] ?? null;
+    83   133x              $ttl = $expiresAt === null ? 0 : max(1, (int) ceil($expiresAt - $now));
+    84   133x              $groups[$ttl][$this->prefix . $key] = $entry;
     85                 }
     86
+    87   133x          $stored = true;
     88
+    89   133x          foreach ($groups as $ttl => $values) {
+    90   133x              $stored = apcu_store($values, null, $ttl) === [] && $stored;
     91                 }
     92
+    93   133x          return $stored;
     94             }
     95
     96             #[Override]
+    97    23x      public function delete(array $keys): bool
     98             {
+    99    23x          apcu_delete(array_map(fn(string $key): string => $this->prefix . $key, $keys));
    100
+   101    23x          return true;
    102             }
    103
    104             #[Override]
+   105    24x      public function add(string $key, int $value): bool
    106             {
+   107    24x          return apcu_add($this->prefix . $key, $value);
    108             }
    109
    110             #[Override]
+   111    19x      public function increment(string $key): ?int
    112             {
+   113    19x          $key = $this->prefix . $key;
    114
    115                 do {
+   116    19x              $current = apcu_fetch($key);
    117
+   118    19x              if (!is_int($current)) {
+   119     3x                  return null;
    120                     }
+   121    17x          } while (!apcu_cas($key, $current, $current + 1));
    122
+   123    17x          return $current + 1;
    124             }
    125
    126             #[Override]
+   127     5x      public function lock(string $key): bool
    128             {
+   129     5x          $token = random_int(1, PHP_INT_MAX);
    130
+   131     5x          if (!apcu_add($this->prefix . 'lock@' . $key, $token, (int) ceil($this->lockTimeout))) {
+   132     2x              return false;
    133                 }
    134
+   135     5x          $this->tokens[$key] = $token;
    136
+   137     5x          return true;
    138             }
    139
    140             #[Override]
+   141     5x      public function unlock(string $key): void
    142             {
+   143     5x          $lock = $this->prefix . 'lock@' . $key;
    144
+   145     5x          if (apcu_fetch($lock) === ($this->tokens[$key] ?? null)) {
+   146     5x              apcu_delete($lock);
    147                 }
    148
+   149     5x          unset($this->tokens[$key]);
    150             }
    151
    152             #[Override]
+   153   443x      public function clear(): bool
    154             {
+   155   443x          apcu_delete(new APCUIterator('/^' . preg_quote($this->prefix, '/') . '/', APC_ITER_KEY));
    156
+   157   443x          return true;
    158             }
    159
    160             /**
    161              * @return Entry|int|null
    162              */
+   163   154x      private static function decode(mixed $value): array|int|null
    164             {
+   165   154x          if (!is_array($value)) {
+   166   135x              return is_int($value) ? $value : null;
    167                 }
    168
+   169    53x          if (!array_is_list($value)) {
+   170     2x              return null;
    171                 }
    172
+   173    51x          if (count($value) === 1) {
+   174     5x              return $value;
    175                 }
    176
+   177    46x          if (count($value) === 4) {
+   178    24x              return is_bool($value[1]) && ($value[2] === null || is_float($value[2])) && is_float($value[3]) ? $value : null;
    179                 }
    180
+   181    24x          if (count($value) !== 5 || !is_bool($value[1]) || ($value[2] !== null && !is_float($value[2])) || !is_float($value[3]) || !is_array($value[4])) {
+   182     5x              return null;
    183                 }
    184
+   185    19x          $tags = [];
    186
+   187    19x          foreach ($value[4] as $tag => $version) {
+   188    19x              if (!is_int($version)) {
+   189     1x                  return null;
    190                     }
    191
+   192    18x              $tags[$tag] = $version;
    193                 }
    194
+   195    18x          return [$value[0], $value[1], $value[2], $value[3], $tags];
    196             }
    197         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
