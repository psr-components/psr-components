[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [AltSvc](README.md) / `Registry.php`

# `packages/http-client/src/Internal/AltSvc/Registry.php`

**100.0%** of lines covered: 59 of 59.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-client/src/Internal/AltSvc/Registry.php) at `7d2aeea`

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
     11         use PsrComponents\Http\Client\Internal\Host;
     12
     13         /**
     14          * @internal
     15          */
     16         final class Registry
     17         {
     18             public const int BROKEN = 300;
     19             public const int CAPACITY = 256;
     20             public const string KEY_PREFIX = 'psr_components.alt_svc.';
     21
     22             /** @var array<string, array{h3: int, broken: int}> */
     23             private array $entries = [];
     24
+    25    92x      public function __construct(
     26                 private readonly ?CacheInterface $cache = null,
     27                 private readonly ClockInterface $clock = new SystemClock(),
+    28    92x      ) {}
     29
+    30    85x      public function learn(string $origin, string $field): void
     31             {
+    32    85x          if (!str_starts_with($origin, 'https://')) {
+    33     1x              return;
     34                 }
     35
+    36    84x          $advertisement = Header::parse($field);
     37
+    38    84x          if (!$advertisement instanceof Advertisement) {
+    39     1x              return;
     40                 }
     41
+    42    84x          $now = $this->now();
+    43    84x          $maxAge = 0;
     44
+    45    84x          foreach ($advertisement->alternatives as $alternative) {
+    46    83x              if ($alternative->maxAge > 0 && self::ours($alternative, $origin)) {
+    47    70x                  $maxAge = $alternative->maxAge;
     48
+    49    70x                  break;
     50                     }
     51                 }
     52
+    53    84x          $known = $this->entries[$origin] ?? null;
+    54    84x          $left = ($known['h3'] ?? 0) - $now;
     55
+    56    84x          if ($maxAge > 0 ? $left * 2 >= $maxAge && $maxAge >= $left : $known !== null && $left <= 0) {
+    57     6x              if ($known !== null) {
+    58     6x                  $this->remember($origin, $known, true);
     59                     }
     60
+    61     6x              return;
     62                 }
     63
+    64    84x          $this->store($origin, $maxAge > 0 ? $now + $maxAge : 0, $this->load($origin)['broken'], $now);
     65             }
     66
+    67    85x      public function usable(string $origin): bool
     68             {
+    69    85x          $now = $this->now();
+    70    85x          $entry = $this->load($origin);
     71
+    72    84x          return $entry['h3'] > $now && $entry['broken'] <= $now;
     73             }
     74
+    75    25x      public function broken(string $origin): void
     76             {
+    77    25x          $now = $this->now();
     78
+    79    25x          $this->store($origin, $this->load($origin)['h3'], $now + self::BROKEN, $now);
     80             }
     81
+    82    82x      private static function ours(Alternative $alternative, string $origin): bool
     83             {
+    84    82x          if ($alternative->protocol !== 'h3') {
+    85     4x              return false;
     86                 }
     87
+    88    79x          $separator = strrpos($origin, ':');
     89
+    90    79x          if ($separator === false || $alternative->port !== (int) substr($origin, $separator + 1)) {
+    91     5x              return false;
     92                 }
     93
+    94    76x          $host = Host::of(substr($origin, 8, $separator - 8));
     95
+    96    76x          return $host !== null && ($alternative->host === '' || strtolower($alternative->host) === strtolower($host));
     97             }
     98
+    99    91x      private function now(): int
    100             {
+   101    91x          return $this->clock->now()->getTimestamp();
    102             }
    103
+   104    57x      private static function key(string $origin): string
    105             {
+   106    57x          return self::KEY_PREFIX . sha1($origin);
    107             }
    108
    109             /** @return array{h3: int, broken: int} */
+   110    54x      private static function read(mixed $value, int $now): array
    111             {
+   112    54x          if (\is_array($value) && isset($value['h3'], $value['broken']) && \is_int($value['h3']) && \is_int($value['broken'])) {
+   113    47x              return ['h3' => min($value['h3'], $now + Header::MAX_AGE), 'broken' => min($value['broken'], $now + self::BROKEN)];
    114                 }
    115
+   116    48x          return ['h3' => 0, 'broken' => 0];
    117             }
    118
    119             /** @return array{h3: int, broken: int} */
+   120    91x      private function load(string $origin): array
    121             {
+   122    91x          if (!$this->cache instanceof CacheInterface) {
+   123    34x              return $this->entries[$origin] ?? ['h3' => 0, 'broken' => 0];
    124                 }
    125
    126                 try {
+   127    57x              $read = self::read($this->cache->get(self::key($origin)), $this->now());
+   128     4x          } catch (Exception) {
+   129     3x              return $this->entries[$origin] ?? ['h3' => 0, 'broken' => 0];
    130                 }
    131
+   132    54x          $entry = ['h3' => $read['h3'], 'broken' => max($read['broken'], $this->entries[$origin]['broken'] ?? 0)];
    133
+   134    54x          if ($entry['h3'] > 0 || $entry['broken'] > 0) {
+   135    47x              $this->remember($origin, $entry, false);
    136                 } else {
+   137    48x              unset($this->entries[$origin]);
    138                 }
    139
+   140    54x          return $entry;
    141             }
    142
    143             /** @param array{h3: int, broken: int} $entry */
+   144    88x      private function remember(string $origin, array $entry, bool $written): void
    145             {
+   146    88x          if ($written) {
+   147    86x              unset($this->entries[$origin]);
    148                 }
    149
+   150    88x          $this->entries[$origin] = $entry;
    151
+   152    88x          while (\count($this->entries) > self::CAPACITY) {
+   153     4x              unset($this->entries[array_key_first($this->entries)]);
    154                 }
    155             }
    156
+   157    86x      private function store(string $origin, int $h3, int $broken, int $now): void
    158             {
+   159    86x          $lifetime = max($h3, $broken) - $now;
    160
+   161    86x          $this->remember($origin, ['h3' => $h3, 'broken' => $broken], true);
    162
+   163    86x          if (!$this->cache instanceof CacheInterface) {
+   164    32x              return;
    165                 }
    166
    167                 try {
+   168    54x              if ($lifetime > 0) {
+   169    49x                  $this->cache->set(self::key($origin), ['h3' => $h3, 'broken' => $broken], $lifetime);
    170                     } else {
+   171    52x                  $this->cache->delete(self::key($origin));
    172                     }
+   173     3x          } catch (Exception) {
    174                 }
    175             }
    176         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
