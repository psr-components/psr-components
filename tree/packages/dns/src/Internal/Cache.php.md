[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Cache.php`

# `packages/dns/src/Internal/Cache.php`

**100.0%** of lines covered: 113 of 113.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/dns/src/Internal/Cache.php) at `ffb040d`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-30 | added | 100.0% | [#107 feat\(dns\): add a non-blocking resolver package](https://github.com/psr-components/psr-components/pull/107) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Dns\Internal;
      6
      7         use Closure;
      8         use Psr\Clock\ClockInterface;
      9         use Psr\SimpleCache\CacheException;
     10         use Psr\SimpleCache\CacheInterface;
     11         use PsrComponents\Dns\Record\Svcb;
     12         use PsrComponents\Dns\Record\Txt;
     13         use PsrComponents\Dns\RecordInterface;
     14         use PsrComponents\Dns\Source;
     15         use Throwable;
     16
     17         /** @internal */
     18         final class Cache
     19         {
     20             private const int VERSION = 1;
     21
     22             private const int DAY = 86_400;
     23
     24             private const int BUDGET = 33_554_432;
     25
     26             private const int ENTRY = 1_024;
     27
     28             private const int RECORD = 1_024;
     29
     30             private const int PIECE = 64;
     31
     32             private const int FRAME = 1_024;
     33
     34             private const int ANSWERS = 65_518;
     35
     36             private const int NAME = 253;
     37
     38             private const array NAMES = [2 => 1, 5 => 1, 6 => 2, 12 => 1, 15 => 1, 33 => 1, 35 => 1, 39 => 1, 64 => 1, 65 => 1];
     39
     40             /** @var array<string, array{int, int, Outcome, int}> */
     41             private array $entries = [];
     42
     43             private int $held = 0;
     44
     45             private ?Config $seen = null;
     46
     47             private string $scope = '';
     48
     49             /** @param Closure(): Config $config */
+    50   286x      public function __construct(private readonly Closure $config, private readonly ClockInterface $clock, private readonly ?CacheInterface $shared = null, private readonly int $size = 4_096) {}
     51
+    52   214x      public function get(string $name, int $type): ?Outcome
     53             {
+    54   214x          $scope = $this->scope();
+    55   214x          $key = self::key($name, $type);
+    56   214x          $now = $this->clock->now()->getTimestamp();
+    57   214x          $entry = $this->entries[$key] ?? null;
     58
+    59   214x          if ($entry !== null) {
+    60    50x              unset($this->entries[$key]);
     61
+    62    50x              if ($now < $entry[0]) {
+    63    50x                  $this->entries[$key] = $entry;
     64
+    65    50x                  return self::served($name, $type, $entry[0], $entry[1], $entry[2], $now);
     66                     }
     67
+    68    16x              $this->held -= $entry[3];
     69                 }
     70
+    71   213x          $entry = $this->remembered($scope, $key, $name, $type, $now);
     72
+    73   213x          if ($entry === null) {
+    74   198x              return null;
     75                 }
     76
+    77    18x          $this->keep($key, ...$entry);
     78
+    79    18x          return self::served($name, $type, ...$entry, now: $now);
     80             }
     81
+    82   147x      public function put(Outcome $outcome): void
     83             {
+    84   147x          $ttl = self::life($outcome->ttl, $outcome->records);
     85
+    86   147x          if ($ttl <= 0) {
+    87    30x              return;
     88                 }
     89
+    90   128x          $scope = $this->scope();
+    91   128x          $key = self::key($outcome->name, $outcome->type);
+    92   128x          $now = $this->clock->now()->getTimestamp();
+    93   128x          $this->keep($key, $now + $ttl, $now, $outcome);
     94
+    95   128x          if (!$this->shared instanceof CacheInterface || $outcome->failure instanceof Throwable) {
+    96   113x              return;
     97                 }
     98
     99                 try {
+   100    16x              $this->shared->set(self::shared($scope, $key), [
+   101    16x                  'v' => self::VERSION,
+   102    16x                  'servers' => $scope,
+   103    16x                  'name' => strtolower($outcome->name),
+   104    16x                  'type' => $outcome->type,
+   105    16x                  'at' => $now,
+   106    16x                  'expires' => $now + $ttl,
+   107    16x                  'exists' => $outcome->exists,
+   108    16x                  'records' => array_map(static fn(RecordInterface $record): array => [$record->name, $record->type, $record->ttl, base64_encode($record->data)], $outcome->records),
+   109    16x              ], $ttl);
+   110     5x          } catch (CacheException) {
    111                 }
    112             }
    113
+   114   217x      private function scope(): string
    115             {
+   116   217x          $config = ($this->config)();
    117
+   118   217x          if ($config === $this->seen) {
+   119   147x              return $this->scope;
    120                 }
    121
+   122   217x          $servers = array_map(static fn(array $server): string => $server[0] . ' ' . $server[1], $config->servers);
+   123   217x          sort($servers);
+   124   217x          $scope = hash('sha256', implode("\n", $servers));
    125
+   126   217x          if ($scope !== $this->scope) {
+   127   217x              $this->entries = [];
+   128   217x              $this->held = 0;
    129                 }
    130
+   131   217x          $this->seen = $config;
+   132   217x          $this->scope = $scope;
    133
+   134   217x          return $scope;
    135             }
    136
+   137   140x      private function keep(string $key, int $expires, int $made, Outcome $outcome): void
    138             {
+   139   140x          $this->drop($key);
+   140   140x          $cost = self::cost($outcome);
    141
+   142   140x          if ($cost > self::BUDGET >> 3) {
+   143     3x              return;
    144                 }
    145
+   146   138x          $this->entries[$key] = [$expires, $made, $outcome, $cost];
+   147   138x          $this->held += $cost;
    148
+   149   138x          while (\count($this->entries) > $this->size || $this->held > self::BUDGET) {
+   150     6x              $this->drop((string) array_key_first($this->entries));
    151                 }
    152             }
    153
+   154   140x      private function drop(string $key): void
    155             {
+   156   140x          $entry = $this->entries[$key] ?? null;
    157
+   158   140x          if ($entry !== null) {
+   159     7x              $this->held -= $entry[3];
+   160     7x              unset($this->entries[$key]);
    161                 }
    162             }
    163
+   164   140x      private static function cost(Outcome $outcome): int
    165             {
+   166   140x          $cost = self::ENTRY + ($outcome->failure instanceof Throwable ? self::FRAME * \count($outcome->failure->getTrace()) : 0);
    167
+   168   140x          foreach ($outcome->records as $record) {
+   169   102x              $pieces = match (true) {
+   170   102x                  $record instanceof Txt => \count($record->strings),
+   171    99x                  $record instanceof Svcb => \count($record->params) + \count($record->alpn) + \count($record->ipv4Hints) + \count($record->ipv6Hints),
+   172    98x                  default => 0,
    173                     };
+   174   102x              $cost += self::RECORD + \strlen($record->name) + 6 * \strlen($record->data) + self::PIECE * $pieces;
    175                 }
    176
+   177   140x          return $cost;
    178             }
    179
    180             /** @return array{int, int, Outcome}|null */
+   181   213x      private function remembered(string $scope, string $key, string $name, int $type, int $now): ?array
    182             {
+   183   213x          if (!$this->shared instanceof CacheInterface) {
+   184   144x              return null;
    185                 }
    186
    187                 try {
+   188    70x              $value = $this->shared->get(self::shared($scope, $key));
+   189     1x          } catch (CacheException) {
+   190     1x              return null;
    191                 }
    192
+   193    69x          if (!\is_array($value) || ($value['v'] ?? null) !== self::VERSION || ($value['servers'] ?? null) !== $scope || ($value['name'] ?? null) !== strtolower($name) || ($value['type'] ?? null) !== $type || !\array_key_exists('exists', $value) || !\is_int($at = $value['at'] ?? null) || !\is_int($expires = $value['expires'] ?? null) || $expires <= $now || $expires - $now > self::DAY || $at - $now > self::DAY || $expires - $at > self::DAY) {
+   194    33x              return null;
    195                 }
    196
+   197    39x          $exists = $value['exists'];
+   198    39x          $records = self::records($value['records'] ?? null, $type, max(0, $now - $at), $expires - $now);
    199
+   200    39x          if (($exists !== null && !\is_bool($exists)) || $records === null) {
+   201    21x              return null;
    202                 }
    203
+   204    18x          return [$now + self::life($expires - $now, $records), $now, new Outcome($name, $type, Source::Cache, records: $records, exists: $exists)];
    205             }
    206
    207             /** @return list<RecordInterface>|null */
+   208    39x      private static function records(mixed $values, int $type, int $gone, int $most): ?array
    209             {
+   210    39x          if (!\is_array($values) || !array_is_list($values)) {
+   211     2x              return null;
    212                 }
    213
+   214    37x          $records = [];
+   215    37x          $room = self::ANSWERS;
    216
+   217    37x          foreach ($values as $value) {
+   218    36x              if (!\is_array($value) || !array_is_list($value) || \count($value) !== 4 || !\is_string($value[0]) || !\is_string($value[3])) {
+   219     2x                  return null;
    220                     }
    221
+   222    34x              $bytes = base64_decode($value[3], true);
+   223    34x              $ttl = \is_int($value[2]) ? min($value[2] - $gone, $most) : 0;
    224
+   225    34x              if (!\is_int($value[1]) || $value[1] < 0 || $value[1] > 0xffff || ($type !== 255 && $value[1] !== $type) || $ttl < 1 || $bytes === false || Names::canonical($value[0]) !== $value[0]) {
+   226    12x                  return null;
    227                     }
    228
+   229    22x              $room -= 12 + max(0, \strlen($bytes) - self::NAME * (self::NAMES[$value[1]] ?? 0));
    230
+   231    22x              if ($room < 0) {
+   232     3x                  return null;
    233                     }
    234
    235                     try {
+   236    21x                  $records[] = Records::from($value[0], $value[1], $ttl, $bytes);
+   237     1x              } catch (Malformed) {
+   238     1x                  return null;
    239                     }
    240                 }
    241
+   242    19x          return $records;
    243             }
    244
    245             /** @param list<RecordInterface> $records */
+   246   159x      private static function life(int $ttl, array $records): int
    247             {
+   248   159x          foreach ($records as $record) {
+   249   107x              $ttl = min($ttl, $record->ttl);
    250                 }
    251
+   252   159x          return $ttl;
    253             }
    254
+   255    65x      private static function served(string $name, int $type, int $expires, int $made, Outcome $outcome, int $now): Outcome
    256             {
+   257    65x          $gone = max(0, $now - $made);
    258
+   259    65x          return new Outcome(
+   260    65x              $name,
+   261    65x              $type,
+   262    65x              Source::Cache,
+   263    65x              records: array_map(static fn(RecordInterface $record): RecordInterface => Records::from($record->name, $record->type, min($record->ttl - $gone, $expires - $now), $record->data), $outcome->records),
+   264    65x              exists: $outcome->exists,
+   265    65x              failure: $outcome->failure,
+   266    65x              ttl: $expires - $now,
+   267    65x          );
    268             }
    269
+   270   217x      private static function key(string $name, int $type): string
    271             {
+   272   217x          return strtolower($name) . "\0" . $type;
    273             }
    274
+   275    72x      private static function shared(string $scope, string $key): string
    276             {
+   277    72x          return 'dns.' . substr(hash('sha256', $scope . "\0" . $key), 0, 40);
    278             }
    279         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
