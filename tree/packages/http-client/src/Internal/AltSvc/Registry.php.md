[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [AltSvc](README.md) / `Registry.php`

# `packages/http-client/src/Internal/AltSvc/Registry.php`

**100.0%** of lines covered: 59 of 59.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/AltSvc/Registry.php) at `9babd60`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | added | 100.0% | [#57 feat\(http-client\): Http3::Negotiate with Alt-Svc](https://github.com/psr-components/psr-components/pull/57) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\AltSvc;
      6
      7         use Exception;
      8         use Psr\Clock\ClockInterface;
      9         use Psr\SimpleCache\CacheInterface;
     10         use PsrComponents\Clock\SystemClock;
     11
     12         /**
     13          * @internal
     14          */
     15         final class Registry
     16         {
     17             public const int BROKEN = 300;
     18             public const int CAPACITY = 256;
     19             public const string KEY_PREFIX = 'psr_components.alt_svc.';
     20
     21             /** @var array<string, array{h3: int, broken: int}> */
     22             private array $entries = [];
     23
+    24    83x      public function __construct(
     25                 private readonly ?CacheInterface $cache = null,
     26                 private readonly ClockInterface $clock = new SystemClock(),
+    27    83x      ) {}
     28
+    29    76x      public function learn(string $origin, string $field): void
     30             {
+    31    76x          if (!str_starts_with($origin, 'https://')) {
+    32     1x              return;
     33                 }
     34
+    35    75x          $advertisement = Header::parse($field);
     36
+    37    75x          if (!$advertisement instanceof Advertisement) {
+    38     1x              return;
     39                 }
     40
+    41    75x          $now = $this->now();
+    42    75x          $maxAge = 0;
     43
+    44    75x          foreach ($advertisement->alternatives as $alternative) {
+    45    74x              if ($alternative->maxAge > 0 && self::ours($alternative, $origin)) {
+    46    64x                  $maxAge = $alternative->maxAge;
     47
+    48    64x                  break;
     49                     }
     50                 }
     51
+    52    75x          $known = $this->entries[$origin] ?? null;
+    53    75x          $left = ($known['h3'] ?? 0) - $now;
     54
+    55    75x          if ($maxAge > 0 ? $left * 2 >= $maxAge && $maxAge >= $left : $known !== null && $left <= 0) {
+    56     6x              if ($known !== null) {
+    57     6x                  $this->remember($origin, $known, true);
     58                     }
     59
+    60     6x              return;
     61                 }
     62
+    63    75x          $this->store($origin, $maxAge > 0 ? $now + $maxAge : 0, $this->load($origin)['broken'], $now);
     64             }
     65
+    66    76x      public function usable(string $origin): bool
     67             {
+    68    76x          $now = $this->now();
+    69    76x          $entry = $this->load($origin);
     70
+    71    75x          return $entry['h3'] > $now && $entry['broken'] <= $now;
     72             }
     73
+    74    21x      public function broken(string $origin): void
     75             {
+    76    21x          $now = $this->now();
     77
+    78    21x          $this->store($origin, $this->load($origin)['h3'], $now + self::BROKEN, $now);
     79             }
     80
+    81    73x      private static function ours(Alternative $alternative, string $origin): bool
     82             {
+    83    73x          if ($alternative->protocol !== 'h3') {
+    84     4x              return false;
     85                 }
     86
+    87    70x          $separator = strrpos($origin, ':');
     88
+    89    70x          if ($separator === false || $alternative->port !== (int) substr($origin, $separator + 1)) {
+    90     5x              return false;
     91                 }
     92
+    93    67x          $host = strtolower(trim(substr($origin, 8, $separator - 8), '[]'));
     94
+    95    67x          return $alternative->host === '' || strtolower($alternative->host) === $host;
     96             }
     97
+    98    82x      private function now(): int
     99             {
+   100    82x          return $this->clock->now()->getTimestamp();
    101             }
    102
+   103    52x      private static function key(string $origin): string
    104             {
+   105    52x          return self::KEY_PREFIX . sha1($origin);
    106             }
    107
    108             /** @return array{h3: int, broken: int} */
+   109    49x      private static function read(mixed $value, int $now): array
    110             {
+   111    49x          if (\is_array($value) && isset($value['h3'], $value['broken']) && \is_int($value['h3']) && \is_int($value['broken'])) {
+   112    42x              return ['h3' => min($value['h3'], $now + Header::MAX_AGE), 'broken' => min($value['broken'], $now + self::BROKEN)];
    113                 }
    114
+   115    43x          return ['h3' => 0, 'broken' => 0];
    116             }
    117
    118             /** @return array{h3: int, broken: int} */
+   119    82x      private function load(string $origin): array
    120             {
+   121    82x          if (!$this->cache instanceof CacheInterface) {
+   122    30x              return $this->entries[$origin] ?? ['h3' => 0, 'broken' => 0];
    123                 }
    124
    125                 try {
+   126    52x              $read = self::read($this->cache->get(self::key($origin)), $this->now());
+   127     4x          } catch (Exception) {
+   128     3x              return $this->entries[$origin] ?? ['h3' => 0, 'broken' => 0];
    129                 }
    130
+   131    49x          $entry = ['h3' => $read['h3'], 'broken' => max($read['broken'], $this->entries[$origin]['broken'] ?? 0)];
    132
+   133    49x          if ($entry['h3'] > 0 || $entry['broken'] > 0) {
+   134    42x              $this->remember($origin, $entry, false);
    135                 } else {
+   136    43x              unset($this->entries[$origin]);
    137                 }
    138
+   139    49x          return $entry;
    140             }
    141
    142             /** @param array{h3: int, broken: int} $entry */
+   143    79x      private function remember(string $origin, array $entry, bool $written): void
    144             {
+   145    79x          if ($written) {
+   146    77x              unset($this->entries[$origin]);
    147                 }
    148
+   149    79x          $this->entries[$origin] = $entry;
    150
+   151    79x          while (\count($this->entries) > self::CAPACITY) {
+   152     4x              unset($this->entries[array_key_first($this->entries)]);
    153                 }
    154             }
    155
+   156    77x      private function store(string $origin, int $h3, int $broken, int $now): void
    157             {
+   158    77x          $lifetime = max($h3, $broken) - $now;
    159
+   160    77x          $this->remember($origin, ['h3' => $h3, 'broken' => $broken], true);
    161
+   162    77x          if (!$this->cache instanceof CacheInterface) {
+   163    28x              return;
    164                 }
    165
    166                 try {
+   167    49x              if ($lifetime > 0) {
+   168    44x                  $this->cache->set(self::key($origin), ['h3' => $h3, 'broken' => $broken], $lifetime);
    169                     } else {
+   170    47x                  $this->cache->delete(self::key($origin));
    171                     }
+   172     3x          } catch (Exception) {
    173                 }
    174             }
    175         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
