[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [AltSvc](README.md) / `Registry.php`

# `packages/http-client/src/Internal/AltSvc/Registry.php`

**100.0%** of lines covered: 59 of 59.

[View on GitHub](https://github.com/psr-components/psr-components/blob/18f113a262f346c5826550808bfa2ea3af904fd9/packages/http-client/src/Internal/AltSvc/Registry.php) at `18f113a`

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
+    24    84x      public function __construct(
     25                 private readonly ?CacheInterface $cache = null,
     26                 private readonly ClockInterface $clock = new SystemClock(),
+    27    84x      ) {}
     28
+    29    77x      public function learn(string $origin, string $field): void
     30             {
+    31    77x          if (!str_starts_with($origin, 'https://')) {
+    32     1x              return;
     33                 }
     34
+    35    76x          $advertisement = Header::parse($field);
     36
+    37    76x          if (!$advertisement instanceof Advertisement) {
+    38     1x              return;
     39                 }
     40
+    41    76x          $now = $this->now();
+    42    76x          $maxAge = 0;
     43
+    44    76x          foreach ($advertisement->alternatives as $alternative) {
+    45    75x              if ($alternative->maxAge > 0 && self::ours($alternative, $origin)) {
+    46    65x                  $maxAge = $alternative->maxAge;
     47
+    48    65x                  break;
     49                     }
     50                 }
     51
+    52    76x          $known = $this->entries[$origin] ?? null;
+    53    76x          $left = ($known['h3'] ?? 0) - $now;
     54
+    55    76x          if ($maxAge > 0 ? $left * 2 >= $maxAge && $maxAge >= $left : $known !== null && $left <= 0) {
+    56     6x              if ($known !== null) {
+    57     6x                  $this->remember($origin, $known, true);
     58                     }
     59
+    60     6x              return;
     61                 }
     62
+    63    76x          $this->store($origin, $maxAge > 0 ? $now + $maxAge : 0, $this->load($origin)['broken'], $now);
     64             }
     65
+    66    77x      public function usable(string $origin): bool
     67             {
+    68    77x          $now = $this->now();
+    69    77x          $entry = $this->load($origin);
     70
+    71    76x          return $entry['h3'] > $now && $entry['broken'] <= $now;
     72             }
     73
+    74    22x      public function broken(string $origin): void
     75             {
+    76    22x          $now = $this->now();
     77
+    78    22x          $this->store($origin, $this->load($origin)['h3'], $now + self::BROKEN, $now);
     79             }
     80
+    81    74x      private static function ours(Alternative $alternative, string $origin): bool
     82             {
+    83    74x          if ($alternative->protocol !== 'h3') {
+    84     4x              return false;
     85                 }
     86
+    87    71x          $separator = strrpos($origin, ':');
     88
+    89    71x          if ($separator === false || $alternative->port !== (int) substr($origin, $separator + 1)) {
+    90     5x              return false;
     91                 }
     92
+    93    68x          $host = strtolower(trim(substr($origin, 8, $separator - 8), '[]'));
     94
+    95    68x          return $alternative->host === '' || strtolower($alternative->host) === $host;
     96             }
     97
+    98    83x      private function now(): int
     99             {
+   100    83x          return $this->clock->now()->getTimestamp();
    101             }
    102
+   103    53x      private static function key(string $origin): string
    104             {
+   105    53x          return self::KEY_PREFIX . sha1($origin);
    106             }
    107
    108             /** @return array{h3: int, broken: int} */
+   109    50x      private static function read(mixed $value, int $now): array
    110             {
+   111    50x          if (\is_array($value) && isset($value['h3'], $value['broken']) && \is_int($value['h3']) && \is_int($value['broken'])) {
+   112    43x              return ['h3' => min($value['h3'], $now + Header::MAX_AGE), 'broken' => min($value['broken'], $now + self::BROKEN)];
    113                 }
    114
+   115    44x          return ['h3' => 0, 'broken' => 0];
    116             }
    117
    118             /** @return array{h3: int, broken: int} */
+   119    83x      private function load(string $origin): array
    120             {
+   121    83x          if (!$this->cache instanceof CacheInterface) {
+   122    30x              return $this->entries[$origin] ?? ['h3' => 0, 'broken' => 0];
    123                 }
    124
    125                 try {
+   126    53x              $read = self::read($this->cache->get(self::key($origin)), $this->now());
+   127     4x          } catch (Exception) {
+   128     3x              return $this->entries[$origin] ?? ['h3' => 0, 'broken' => 0];
    129                 }
    130
+   131    50x          $entry = ['h3' => $read['h3'], 'broken' => max($read['broken'], $this->entries[$origin]['broken'] ?? 0)];
    132
+   133    50x          if ($entry['h3'] > 0 || $entry['broken'] > 0) {
+   134    43x              $this->remember($origin, $entry, false);
    135                 } else {
+   136    44x              unset($this->entries[$origin]);
    137                 }
    138
+   139    50x          return $entry;
    140             }
    141
    142             /** @param array{h3: int, broken: int} $entry */
+   143    80x      private function remember(string $origin, array $entry, bool $written): void
    144             {
+   145    80x          if ($written) {
+   146    78x              unset($this->entries[$origin]);
    147                 }
    148
+   149    80x          $this->entries[$origin] = $entry;
    150
+   151    80x          while (\count($this->entries) > self::CAPACITY) {
+   152     4x              unset($this->entries[array_key_first($this->entries)]);
    153                 }
    154             }
    155
+   156    78x      private function store(string $origin, int $h3, int $broken, int $now): void
    157             {
+   158    78x          $lifetime = max($h3, $broken) - $now;
    159
+   160    78x          $this->remember($origin, ['h3' => $h3, 'broken' => $broken], true);
    161
+   162    78x          if (!$this->cache instanceof CacheInterface) {
+   163    28x              return;
    164                 }
    165
    166                 try {
+   167    50x              if ($lifetime > 0) {
+   168    45x                  $this->cache->set(self::key($origin), ['h3' => $h3, 'broken' => $broken], $lifetime);
    169                     } else {
+   170    48x                  $this->cache->delete(self::key($origin));
    171                     }
+   172     3x          } catch (Exception) {
    173                 }
    174             }
    175         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
