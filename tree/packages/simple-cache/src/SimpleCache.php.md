[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [simple-cache](../README.md) / [src](README.md) / `SimpleCache.php`

# `packages/simple-cache/src/SimpleCache.php`

**100.0%** of lines covered: 79 of 79.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/simple-cache/src/SimpleCache.php) at `9babd60`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\SimpleCache;
      6
      7         use DateInterval;
      8         use Generator;
      9         use Override;
     10         use Psr\Cache\CacheItemInterface;
     11         use Psr\Cache\CacheItemPoolInterface;
     12         use Psr\Cache\InvalidArgumentException as PoolInvalidArgument;
     13         use Psr\SimpleCache\CacheInterface;
     14         use PsrComponents\Cache\Cache;
     15         use PsrComponents\Cache\MemoryPool;
     16         use PsrComponents\SimpleCache\Exceptions\InvalidKey;
     17         use PsrComponents\SimpleCache\Exceptions\ValueNotSerializable;
     18         use PsrComponents\SimpleCache\Internal\Failures;
     19         use PsrComponents\SimpleCache\Internal\Keys;
     20         use PsrComponents\SimpleCache\Internal\Ttl;
     21         use PsrComponents\SimpleCache\Internal\Values;
     22
     23         final readonly class SimpleCache implements CacheInterface
     24         {
     25             private ?Cache $ours;
     26
+    27  1176x      public function __construct(private CacheItemPoolInterface $pool = new MemoryPool())
     28             {
+    29  1176x          $this->ours = $pool instanceof Cache ? $pool : null;
     30             }
     31
     32             /**
     33              * @throws InvalidKey
     34              */
     35             #[Override]
+    36   263x      public function get(string $key, mixed $default = null): mixed
     37             {
+    38   263x          if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
+    39    61x              Keys::key($key);
     40                 }
     41
     42                 try {
+    43   202x              if ($this->ours instanceof Cache) {
+    44   153x                  return $this->ours->fetch($key, $default);
     45                     }
     46
+    47    49x              $item = $this->pool->getItem($key);
     48
+    49    46x              return $item->isHit() ? $item->get() : $default;
+    50     3x          } catch (PoolInvalidArgument $failure) {
+    51     2x              throw Failures::from([$key], $failure);
     52                 }
     53             }
     54
     55             /**
     56              * @throws InvalidKey
     57              * @throws ValueNotSerializable
     58              */
     59             #[Override]
+    60   266x      public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
     61             {
+    62   266x          if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
+    63    62x              Keys::key($key);
     64                 }
     65
     66                 try {
+    67   204x              if ($this->ours instanceof Cache && !$ttl instanceof DateInterval) {
+    68   159x                  return $this->ours->put($key, $value, $ttl);
     69                     }
     70
+    71    52x              if (Ttl::past($ttl)) {
+    72     8x                  return $this->pool->deleteItem($key);
     73                     }
     74
+    75    49x              if ($this->ours instanceof Cache) {
+    76     5x                  return $this->ours->put($key, $value, $ttl);
     77                     }
     78
+    79    44x              return $this->pool->save($this->pool->getItem($key)->set($value)->expiresAfter($ttl));
+    80     3x          } catch (PoolInvalidArgument $failure) {
+    81     3x              throw Failures::from([$key], $failure);
     82                 }
     83             }
     84
     85             /**
     86              * @throws InvalidKey
     87              */
     88             #[Override]
+    89    89x      public function delete(string $key): bool
     90             {
+    91    89x          Keys::key($key);
     92
     93                 try {
+    94    27x              return $this->pool->deleteItem($key);
+    95     1x          } catch (PoolInvalidArgument $failure) {
+    96     1x              throw Failures::from([$key], $failure);
     97                 }
     98             }
     99
    100             #[Override]
+   101  1065x      public function clear(): bool
    102             {
+   103  1065x          return $this->pool->clear();
    104             }
    105
    106             /**
    107              * @param iterable<mixed> $keys
    108              * @return iterable<string, mixed>
    109              * @throws InvalidKey
    110              */
    111             #[Override]
+   112   172x      public function getMultiple(iterable $keys, mixed $default = null): iterable
    113             {
+   114   172x          $keys = Keys::unique($keys);
+   115    74x          $found = [];
    116
+   117    74x          if ($keys !== [] && $this->ours instanceof Cache) {
    118                     try {
+   119    54x                  return $this->ours->fetchMany($keys, $default);
+   120     1x              } catch (PoolInvalidArgument $failure) {
+   121     1x                  throw Failures::from($keys, $failure);
    122                     }
    123                 }
    124
+   125    20x          if ($keys !== []) {
    126                     try {
    127                         /** @var iterable<CacheItemInterface> $items */
+   128    18x                  $items = $this->pool->getItems($keys);
    129
+   130    15x                  foreach ($items as $item) {
+   131    15x                      if ($item->isHit()) {
+   132    13x                          $found[$item->getKey()] = $item->get();
    133                             }
    134                         }
+   135     3x              } catch (PoolInvalidArgument $failure) {
+   136     3x                  throw Failures::from($keys, $failure);
    137                     }
    138                 }
    139
+   140    17x          return (static function () use ($keys, $found, $default): Generator {
+   141    17x              foreach ($keys as $key) {
+   142    15x                  yield $key => array_key_exists($key, $found) ? $found[$key] : $default;
    143                     }
+   144    17x          })();
    145             }
    146
    147             /**
    148              * @param iterable<mixed, mixed> $values
    149              * @throws InvalidKey
    150              * @throws ValueNotSerializable
    151              */
    152             #[Override]
+   153   171x      public function setMultiple(iterable $values, int|DateInterval|null $ttl = null): bool
    154             {
+   155   171x          $entries = Keys::entries($values);
    156
+   157    99x          if ($entries === []) {
+   158     2x              return true;
    159                 }
    160
+   161    97x          $past = Ttl::past($ttl);
+   162    97x          $values = [];
    163
+   164    97x          foreach ($entries as [$key, $value]) {
+   165    97x              if (!$past) {
+   166    90x                  Values::check($key, $value);
    167                     }
    168
+   169    97x              $values[$key] = $value;
    170                 }
    171
+   172    90x          $keys = array_map(strval(...), array_keys($values));
    173
    174                 try {
+   175    90x              if ($past) {
+   176     9x                  return $this->pool->deleteItems($keys);
    177                     }
    178
+   179    83x              $saved = true;
    180
+   181    83x              if ($this->ours instanceof Cache) {
+   182    62x                  foreach ($keys as $key) {
+   183    62x                      $saved = $this->ours->put($key, $values[$key], $ttl) && $saved;
    184                         }
    185
+   186    62x                  return $saved;
    187                     }
    188
+   189    21x              $seen = [];
    190                     /** @var iterable<CacheItemInterface> $items */
+   191    21x              $items = $this->pool->getItems($keys);
    192
+   193    19x              foreach ($items as $item) {
+   194    18x                  $seen[] = $item->getKey();
+   195    18x                  $saved = $this->pool->saveDeferred($item->set($values[$item->getKey()])->expiresAfter($ttl)) && $saved;
    196                     }
    197
+   198    19x              foreach (array_diff($keys, $seen) as $key) {
+   199     1x                  $saved = $this->pool->saveDeferred($this->pool->getItem($key)->set($values[$key])->expiresAfter($ttl)) && $saved;
    200                     }
    201
+   202    19x              return $this->pool->commit() && $saved;
+   203     3x          } catch (PoolInvalidArgument $failure) {
+   204     3x              throw Failures::from($keys, $failure);
    205                 }
    206             }
    207
    208             /**
    209              * @param iterable<mixed> $keys
    210              * @throws InvalidKey
    211              */
    212             #[Override]
+   213    93x      public function deleteMultiple(iterable $keys): bool
    214             {
+   215    93x          $keys = Keys::list($keys);
    216
+   217    17x          if ($keys === []) {
+   218     7x              return true;
    219                 }
    220
    221                 try {
+   222    15x              return $this->pool->deleteItems($keys);
+   223     2x          } catch (PoolInvalidArgument $failure) {
+   224     2x              throw Failures::from($keys, $failure);
    225                 }
    226             }
    227
    228             /**
    229              * @throws InvalidKey
    230              */
    231             #[Override]
+   232   110x      public function has(string $key): bool
    233             {
+   234   110x          Keys::key($key);
    235
    236                 try {
+   237    49x              return $this->pool->hasItem($key);
+   238     1x          } catch (PoolInvalidArgument $failure) {
+   239     1x              throw Failures::from([$key], $failure);
    240                 }
    241             }
    242         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
