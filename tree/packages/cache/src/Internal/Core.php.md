[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [cache](../../README.md) / [src](../README.md) / [Internal](README.md) / `Core.php`

# `packages/cache/src/Internal/Core.php`

**100.0%** of lines covered: 347 of 347.

[View on GitHub](https://github.com/psr-components/psr-components/blob/d2f0bda566c09fb0f125d1bb2d480a216a6ca0da/packages/cache/src/Internal/Core.php) at `d2f0bda`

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
      9         use DateTimeImmutable;
     10         use Psr\Cache\CacheItemInterface;
     11         use Psr\Clock\ClockInterface;
     12         use Psr\EventDispatcher\EventDispatcherInterface;
     13         use PsrComponents\Cache\CacheItem;
     14         use PsrComponents\Cache\Events\CacheHit;
     15         use PsrComponents\Cache\Events\CacheMiss;
     16         use PsrComponents\Cache\Events\CacheWriteFailed;
     17         use PsrComponents\Cache\Events\CacheWritten;
     18         use PsrComponents\Cache\Events\Operation;
     19         use PsrComponents\Cache\Events\TagsInvalidated;
     20         use PsrComponents\Cache\Events\ValueComputed;
     21         use PsrComponents\Cache\Exceptions\InvalidBeta;
     22         use PsrComponents\Cache\Exceptions\InvalidKey;
     23         use PsrComponents\Cache\Exceptions\InvalidOption;
     24         use PsrComponents\Clock\SystemClock;
     25         use PsrComponents\Clock\Waiting;
     26         use Random\IntervalBoundary;
     27         use Random\Randomizer;
     28
     29         /**
     30          * @internal
     31          * @psalm-import-type Entry from Store
     32          */
     33         final class Core
     34         {
     35             private const string TAG = 'tag@';
     36
     37             /** @var array<array-key, Entry> */
     38             private array $deferred = [];
     39
     40             private readonly bool $system;
     41
     42             /** @var Closure(string): CacheItem */
     43             private readonly Closure $miss;
     44
     45             /** @var Closure(string, mixed, ?float, array<array-key, int>): CacheItem */
     46             private readonly Closure $hit;
     47
     48             /** @var Closure(CacheItem): (float|false|null) */
     49             private readonly Closure $expiry;
     50
     51             /** @var Closure(string, mixed): CacheItem */
     52             private readonly Closure $plain;
     53
     54             private readonly bool $exact;
     55
     56             /**
     57              * @param (Closure(string, mixed, ?DateTimeImmutable, list<string>): void)|null $onSave
     58              * @param (Closure(list<string>): void)|null $onInvalidate
     59              */
+    60  1901x      public function __construct(
     61                 private readonly Store $store,
     62                 private readonly string $namespace,
     63                 private readonly ?int $defaultLifetime,
     64                 private readonly float $lockTimeout,
     65                 private readonly ClockInterface $clock,
     66                 private readonly ?EventDispatcherInterface $dispatcher,
     67                 private readonly Randomizer $randomizer,
     68                 private readonly ?Closure $onSave = null,
     69                 private readonly ?Closure $onInvalidate = null,
     70             ) {
     71                 try {
+    72  1901x              Keys::namespace($namespace);
+    73     1x          } catch (InvalidKey $error) {
+    74     1x              throw new InvalidOption('namespace', sprintf('"%s" %s; use letters, digits, dots and dashes, such as "my-sdk"', addcslashes($namespace, "\0..\37\177"), $error->reason));
     75                 }
     76
+    77  1900x          if ($defaultLifetime !== null && $defaultLifetime < 1) {
+    78     2x              throw new InvalidOption('defaultLifetime', sprintf('must be 1 or more seconds; got %d. Pass null for no expiry', $defaultLifetime));
     79                 }
     80
+    81  1898x          if (!is_finite($lockTimeout) || $lockTimeout <= 0.0) {
+    82     2x              throw new InvalidOption('lockTimeout', sprintf('must be a finite number of seconds greater than 0; got %s. Pass a number of seconds, such as 10', is_nan($lockTimeout) ? 'NAN' : (string) $lockTimeout));
     83                 }
     84
+    85  1896x          $this->system = $clock instanceof SystemClock;
+    86  1896x          [$this->miss, $this->hit, $this->expiry, $this->plain] = Items::factory($clock, $defaultLifetime);
+    87  1896x          $this->exact = $store instanceof MemoryStore;
     88             }
     89
+    90   319x      public function __destruct()
     91             {
+    92   319x          $this->commit();
     93             }
     94
+    95   197x      public function fetch(string $key, mixed $default = null): mixed
     96             {
+    97   197x          if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
+    98     8x              throw Keys::invalid($key);
     99                 }
    100
+   101   189x          $value = null;
+   102   189x          $entry = $this->lookup($key, $value);
    103
+   104   189x          if ($this->dispatcher instanceof EventDispatcherInterface) {
+   105     6x              $this->observe($key, $entry !== null);
    106                 }
    107
+   108   189x          return $entry === null ? $default : $value;
    109             }
    110
    111             /**
    112              * @param array<array-key, string> $keys
    113              * @return iterable<string, mixed>
    114              */
+   115    81x      public function fetchMany(array $keys, mixed $default = null): iterable
    116             {
+   117    81x          $keys = self::keys($keys);
+   118    61x          $values = [];
    119
+   120    61x          if ($keys !== []) {
+   121    61x              $this->load($keys, $values);
    122                 }
    123
+   124    61x          if ($this->dispatcher instanceof EventDispatcherInterface) {
+   125     3x              foreach ($keys as $key) {
+   126     3x                  $this->observe($key, array_key_exists($key, $values));
    127                     }
    128                 }
    129
+   130    61x          return (static function () use ($keys, $values, $default): iterable {
+   131    61x              foreach ($keys as $key) {
+   132    61x                  yield $key => array_key_exists($key, $values) ? $values[$key] : $default;
    133                     }
+   134    61x          })();
    135             }
    136
+   137   239x      public function put(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    138             {
+   139   239x          if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
+   140     8x              throw Keys::invalid($key);
    141                 }
    142
+   143   235x          if (!$this->onSave instanceof Closure && !$ttl instanceof DateInterval) {
+   144   154x              if ($ttl !== null && $ttl <= 0) {
+   145    12x                  return $this->deleteItems([$key]);
    146                     }
    147
+   148   154x              $serialized = !Codec::plain($key, $value);
+   149   154x              $payload = $serialized ? Codec::freeze($key, $value) : $value;
+   150   150x              $now = $this->now();
+   151   150x              $lifetime = $ttl ?? $this->defaultLifetime;
+   152   150x              unset($this->deferred[$key]);
    153
+   154   150x              return $this->persistOne($key, self::record($payload, $serialized, $lifetime === null ? null : $now + (float) $lifetime, 0.0, []), $now, Operation::Save);
    155                 }
    156
+   157    94x          if ($ttl === null) {
+   158    74x              return $this->write(($this->miss)($key)->set($value), 0.0);
    159                 }
    160
+   161    44x          $now = DateTimeImmutable::createFromInterface($this->clock->now());
+   162    44x          $until = $ttl instanceof DateInterval ? $now->add($ttl) : $now->modify("+{$ttl} seconds");
    163
+   164    44x          if ($until <= $now) {
+   165    17x              return $this->deleteItems([$key]);
    166                 }
    167
+   168    27x          return $this->write(($this->miss)($key)->set($value)->expiresAt($until), 0.0);
    169             }
    170
    171             /**
    172              * @param array<array-key, mixed> $values
    173              */
+   174   120x      public function putMany(array $values, int|DateInterval|null $ttl = null): bool
    175             {
+   176   120x          $keys = self::keys(array_map(strval(...), array_keys($values)));
    177
+   178   112x          if ($this->onSave instanceof Closure) {
+   179    28x              foreach ($values as $key => $value) {
+   180    28x                  if (!Codec::plain((string) $key, $value)) {
+   181     5x                      Codec::freeze((string) $key, $value);
    182                         }
    183                     }
    184
+   185    24x              $saved = true;
    186
+   187    24x              foreach ($values as $key => $value) {
+   188    24x                  $saved = $this->put((string) $key, $value, $ttl) && $saved;
    189                     }
    190
+   191    24x              return $saved;
    192                 }
    193
+   194    84x          if ($ttl instanceof DateInterval) {
+   195    13x              $from = DateTimeImmutable::createFromInterface($this->clock->now());
+   196    13x              $now = (float) $from->format('U.u');
+   197    13x              $expiresAt = (float) $from->add($ttl)->format('U.u');
    198                 } else {
+   199    77x              $now = $this->now();
+   200    77x              $lifetime = $ttl ?? $this->defaultLifetime;
+   201    77x              $expiresAt = $lifetime === null ? null : $now + (float) $lifetime;
    202                 }
    203
+   204    84x          if ($expiresAt !== null && $expiresAt <= $now) {
+   205    16x              return $this->deleteItems($keys);
    206                 }
    207
+   208    69x          $entries = [];
    209
+   210    69x          foreach ($values as $key => $value) {
+   211    69x              $serialized = !Codec::plain((string) $key, $value);
+   212    69x              $entries[$key] = self::record($serialized ? Codec::freeze((string) $key, $value) : $value, $serialized, $expiresAt, 0.0, []);
    213                 }
    214
+   215    60x          foreach ($keys as $key) {
+   216    60x              unset($this->deferred[$key]);
    217                 }
    218
+   219    60x          return $entries === [] || $this->persist($entries, Operation::Save);
    220             }
    221
+   222   539x      public function getItem(string $key): CacheItem
    223             {
+   224   539x          if ($this->exact) {
+   225   266x              $entry = $this->deferred[$key] ?? $this->store->one($key);
    226
+   227   266x              if (is_array($entry) && !$this->dispatcher instanceof EventDispatcherInterface && !isset($entry[4]) && !($entry[1] ?? false)) {
+   228    81x                  $expiresAt = $entry[2] ?? null;
    229
+   230    81x                  if ($expiresAt === null) {
+   231    73x                      return ($this->plain)($key, $entry[0]);
    232                         }
    233
+   234    10x                  if ($expiresAt > ($this->system ? microtime(true) : (float) $this->clock->now()->format('U.u'))) {
+   235     8x                      return ($this->hit)($key, $entry[0], $expiresAt, []);
    236                         }
    237                     }
    238
+   239   263x              if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
+   240    23x                  throw Keys::invalid($key);
    241                     }
    242                 } else {
+   243   273x              if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
+   244    22x                  throw Keys::invalid($key);
    245                     }
    246
+   247   251x              $entry = $this->deferred[$key] ?? $this->store->one($key);
    248                 }
+   249   492x          $value = null;
    250
+   251   492x          if (is_array($entry)) {
+   252   171x              $expiresAt = $entry[2] ?? null;
    253
+   254   171x              if (($expiresAt !== null && $expiresAt <= ($this->system ? microtime(true) : (float) $this->clock->now()->format('U.u'))) || (($entry[4] ?? []) !== [] && !$this->tagged($entry))) {
+   255    33x                  $entry = null;
+   256   155x              } elseif (!($entry[1] ?? false)) {
+   257    83x                  $value = $entry[0];
    258                     } else {
+   259    81x                  $ok = false;
+   260    81x                  $value = Codec::thaw($entry[0], $ok);
+   261    81x                  $entry = $ok ? $entry : null;
    262                     }
    263                 } else {
+   264   485x              $entry = null;
    265                 }
    266
+   267   492x          if ($this->dispatcher instanceof EventDispatcherInterface) {
+   268    10x              $this->observe($key, $entry !== null);
    269                 }
    270
+   271   492x          return $entry === null ? ($this->miss)($key) : ($this->hit)($key, $value, $entry[2] ?? null, $entry[4] ?? []);
    272             }
    273
    274             /**
    275              * @param array<array-key, string> $keys
    276              * @return iterable<string, CacheItem>
    277              */
+   278   124x      public function getItems(array $keys): iterable
    279             {
+   280   124x          $keys = self::keys($keys);
+   281    32x          $items = $keys === [] ? [] : $this->read($keys);
    282
+   283    32x          return (static function () use ($keys, $items): iterable {
+   284    29x              foreach ($keys as $key) {
+   285    25x                  yield $key => $items[$key];
    286                     }
+   287    32x          })();
    288             }
    289
+   290   274x      public function hasItem(string $key): bool
    291             {
+   292   274x          $value = null;
    293
+   294   274x          return $this->lookup(Keys::key($key), $value) !== null;
    295             }
    296
+   297  1577x      public function clear(): bool
    298             {
+   299  1577x          $this->deferred = [];
    300
+   301  1577x          if ($this->store->clear()) {
+   302  1575x              return true;
    303                 }
    304
+   305     2x          $this->failed([], Operation::Clear);
    306
+   307     2x          return false;
    308             }
    309
+   310    96x      public function deleteItem(string $key): bool
    311             {
+   312    96x          return $this->deleteItems([$key]);
    313             }
    314
    315             /**
    316              * @param array<array-key, string> $keys
    317              */
+   318   246x      public function deleteItems(array $keys): bool
    319             {
+   320   246x          $keys = self::keys($keys);
    321
+   322   110x          foreach ($keys as $key) {
+   323   110x              unset($this->deferred[$key]);
    324                 }
    325
+   326   110x          if ($keys === [] || $this->store->delete($keys)) {
+   327   108x              return true;
    328                 }
    329
+   330     2x          $this->failed($keys, Operation::Delete);
    331
+   332     2x          return false;
    333             }
    334
+   335   321x      public function save(CacheItemInterface $item): bool
    336             {
+   337   321x          return $this->write($item, 0.0);
    338             }
    339
+   340   431x      private function write(CacheItemInterface $item, float $delta): bool
    341             {
+   342   431x          $key = $item->getKey();
+   343   431x          $entry = $this->entry($item, $delta);
+   344   405x          unset($this->deferred[$key]);
    345
+   346   405x          if ($entry === null) {
+   347     8x              $this->failed([$key], Operation::Save);
    348
+   349     8x              return false;
    350                 }
    351
+   352   399x          return $this->persistOne($key, $entry, $this->now(), Operation::Save);
    353             }
    354
+   355   164x      public function saveDeferred(CacheItemInterface $item): bool
    356             {
+   357   164x          $key = $item->getKey();
+   358   164x          $entry = $this->entry($item, 0.0);
    359
+   360   140x          if ($entry === null) {
+   361     8x              unset($this->deferred[$key]);
+   362     8x              $this->failed([$key], Operation::Save);
    363
+   364     8x              return false;
    365                 }
    366
+   367   132x          $this->deferred[$key] = $entry;
    368
+   369   132x          return true;
    370             }
    371
+   372   372x      public function commit(): bool
    373             {
+   374   372x          if ($this->deferred === []) {
+   375   332x              return true;
    376                 }
    377
+   378    58x          $entries = $this->deferred;
+   379    58x          $this->deferred = [];
    380
+   381    58x          return $this->persist($entries, Operation::Commit);
    382             }
    383
    384             /**
    385              * @param Closure(CacheItem): mixed $compute
    386              * @throws InvalidBeta
    387              */
+   388    41x      public function get(string $key, Closure $compute, float $beta = 1.0): mixed
    389             {
+   390    41x          if (is_nan($beta) || $beta < 0.0) {
+   391     2x              throw new InvalidBeta($beta);
    392                 }
    393
+   394    39x          if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
+   395     4x              throw Keys::invalid($key);
    396                 }
    397
+   398    35x          $value = null;
+   399    35x          $entry = $this->lookup($key, $value);
    400
+   401    35x          if ($this->dispatcher instanceof EventDispatcherInterface) {
+   402     1x              $this->observe($key, $entry !== null);
    403                 }
    404
+   405    35x          if ($entry !== null) {
+   406    21x              if ((!isset($entry[2]) && $beta !== INF) || !$this->early($entry, $beta) || InFlight::busy($this->flight($key)) || !$this->store->lock($key)) {
+   407    16x                  return $value;
    408                     }
    409
+   410     6x              return $this->compute($key, $compute, true, true);
    411                 }
    412
+   413    25x          $deadline = null;
+   414    25x          $flight = $this->flight($key);
    415
+   416    25x          while (true) {
+   417    25x              $busy = InFlight::busy($flight);
    418
+   419    25x              if ($busy && !InFlight::waitable($flight)) {
+   420     2x                  return $this->compute($key, $compute, false, false);
    421                     }
    422
+   423    25x              if (!$busy && $this->store->lock($key)) {
+   424    22x                  if ($this->lookup($key, $value) !== null) {
+   425     1x                      $this->store->unlock($key);
    426
+   427     1x                      return $value;
    428                         }
    429
+   430    21x                  return $this->compute($key, $compute, true, false);
    431                     }
    432
+   433     6x              $deadline ??= $this->clock->now()->modify(sprintf('+%d microseconds', (int) round($this->lockTimeout * 1_000_000.0)));
    434
+   435     6x              if ($this->clock->now() >= $deadline || !Waiting::wait($this->clock, 0.01)) {
+   436     3x                  return $this->compute($key, $compute, false, false);
    437                     }
    438
+   439     5x              if ($this->lookup($key, $value) !== null) {
+   440     3x                  return $value;
    441                     }
    442                 }
    443             }
    444
+   445    83x      public function invalidateTags(string ...$tags): bool
    446             {
+   447    83x          $tags = array_values($tags);
    448
+   449    83x          foreach ($tags as $tag) {
+   450    83x              Keys::tag($tag);
    451                 }
    452
+   453    79x          $failed = false;
    454
+   455    79x          foreach ($tags as $tag) {
+   456    79x              $key = self::TAG . $tag;
+   457    79x              $failed = !$this->bump($key) || $failed;
    458                 }
    459
+   460    79x          if ($failed) {
+   461     1x              $this->failed([], Operation::InvalidateTags);
    462
+   463     1x              return false;
    464                 }
    465
+   466    79x          $this->onInvalidate?->__invoke($tags);
+   467    79x          $this->dispatcher?->dispatch(new TagsInvalidated($this->namespace, $tags));
    468
+   469    79x          return true;
    470             }
    471
+   472    79x      private function bump(string $key): bool
    473             {
+   474    79x          return array_any([1, 2], fn(int $ignored): bool => $this->store->increment($key) !== null || !isset($this->store->fetch([$key])[$key]));
    475             }
    476
    477             /**
    478              * @param array<array-key, mixed> $keys
    479              * @return list<string>
    480              */
+   481   457x      private static function keys(array $keys): array
    482             {
+   483   457x          $valid = [];
    484
+   485   457x          foreach ($keys as $key) {
+   486   453x              if (!is_string($key)) {
+   487    76x                  Keys::each($valid);
    488
+   489    76x                  throw Keys::type($key);
    490                     }
    491
+   492   453x              $valid[] = $key;
    493                 }
    494
+   495   385x          if (in_array('', $valid, true) || strpbrk(implode('', $valid), Keys::RESERVED) !== false) {
+   496   143x              Keys::each($valid);
    497                 }
    498
+   499   245x          return $valid;
    500             }
    501
    502             /**
    503              * @param list<string> $keys
    504              * @return array<array-key, CacheItem>
    505              */
+   506    28x      private function read(array $keys): array
    507             {
+   508    28x          $values = [];
+   509    28x          $entries = $this->load($keys, $values);
+   510    28x          $items = [];
    511
+   512    28x          foreach ($keys as $key) {
+   513    28x              $entry = $entries[$key] ?? null;
+   514    28x              $items[$key] = $entry === null ? ($this->miss)($key) : $this->item($key, $entry, $values[$key]);
    515
+   516    28x              if ($this->dispatcher instanceof EventDispatcherInterface) {
+   517     3x                  $this->observe($key, $entry !== null);
    518                     }
    519                 }
    520
+   521    28x          return $items;
    522             }
    523
    524             /**
    525              * @param list<string> $keys
    526              * @param array<array-key, mixed> $values
    527              * @param-out array<array-key, mixed> $values
    528              * @return array<array-key, Entry>
    529              */
+   530    85x      private function load(array $keys, array &$values): array
    531             {
+   532    85x          if ($this->deferred === []) {
+   533    78x              $found = $this->store->fetch($keys);
    534                 } else {
+   535     7x              $found = [];
+   536     7x              $fetch = [];
    537
+   538     7x              foreach ($keys as $key) {
+   539     7x                  if (isset($this->deferred[$key])) {
+   540     7x                      $found[$key] = $this->deferred[$key];
    541                         } else {
+   542     7x                      $fetch[] = $key;
    543                         }
    544                     }
    545
+   546     7x              if ($fetch !== []) {
+   547     7x                  $found += $this->store->fetch($fetch);
    548                     }
    549                 }
    550
+   551    85x          $entries = [];
+   552    85x          $tagged = false;
    553
+   554    85x          foreach ($found as $key => $entry) {
+   555    69x              if (is_array($entry)) {
+   556    69x                  $entries[$key] = $entry;
+   557    69x                  $tagged = $tagged || ($entry[4] ?? []) !== [];
    558                     }
    559                 }
    560
+   561    85x          $counters = $tagged ? $this->counters($entries) : [];
+   562    85x          $now = null;
+   563    85x          $hits = [];
    564
+   565    85x          foreach ($entries as $key => $entry) {
+   566    69x              $expiresAt = $entry[2] ?? null;
    567
+   568    69x              if ($expiresAt !== null && $expiresAt <= ($now ??= $this->now())) {
+   569     5x                  continue;
    570                     }
    571
+   572    68x              if (($entry[4] ?? []) !== [] && !self::current($entry, $counters)) {
+   573     1x                  continue;
    574                     }
    575
+   576    68x              if (!($entry[1] ?? false)) {
+   577    51x                  $values[$key] = $entry[0];
+   578    51x                  $hits[$key] = $entry;
    579
+   580    51x                  continue;
    581                     }
    582
+   583    19x              $ok = false;
+   584    19x              $value = Codec::thaw($entry[0], $ok);
    585
+   586    19x              if ($ok) {
+   587    19x                  $values[$key] = $value;
+   588    19x                  $hits[$key] = $entry;
    589                     }
    590                 }
    591
+   592    85x          return $hits;
    593             }
    594
    595             /**
    596              * @param-out mixed $value
    597              * @return Entry|null
    598              */
+   599   433x      private function lookup(string $key, mixed &$value): ?array
    600             {
+   601   433x          $entry = $this->deferred[$key] ?? $this->store->one($key);
    602
+   603   433x          if (!is_array($entry)) {
+   604   210x              return null;
    605                 }
    606
+   607   282x          $expiresAt = $entry[2] ?? null;
    608
+   609   282x          if ($expiresAt !== null && $expiresAt <= $this->now()) {
+   610    47x              return null;
    611                 }
    612
+   613   264x          if (($entry[4] ?? []) !== [] && !$this->tagged($entry)) {
+   614    39x              return null;
    615                 }
    616
+   617   251x          if (!($entry[1] ?? false)) {
+   618   189x              $value = $entry[0];
    619
+   620   189x              return $entry;
    621                 }
    622
+   623    66x          $ok = false;
+   624    66x          $value = Codec::thaw($entry[0], $ok);
    625
+   626    66x          return $ok ? $entry : null;
    627             }
    628
    629             /**
    630              * @param Entry $entry
    631              */
+   632    82x      private function tagged(array $entry): bool
    633             {
+   634    82x          $tags = $entry[4] ?? [];
    635
+   636    82x          if (count($tags) === 1) {
+   637    73x              $tag = array_key_first($tags);
    638
+   639    73x              return $this->store->one(self::TAG . $tag) === $tags[$tag];
    640                 }
    641
+   642    18x          return self::current($entry, $this->counters([$entry]));
    643             }
    644
+   645   666x      private function now(): float
    646             {
+   647   666x          return $this->system ? microtime(true) : (float) $this->clock->now()->format('U.u');
    648             }
    649
    650             /**
    651              * @param Entry $entry
    652              */
+   653    12x      private function item(string $key, array $entry, mixed $value): CacheItem
    654             {
+   655    12x          return ($this->hit)($key, $value, $entry[2] ?? null, $entry[4] ?? []);
    656             }
    657
+   658    14x      private function observe(string $key, bool $hit): void
    659             {
+   660    14x          $this->dispatcher?->dispatch($hit ? new CacheHit($this->namespace, $key) : new CacheMiss($this->namespace, $key));
    661             }
    662
+   663    30x      private function flight(string $key): string
    664             {
+   665    30x          return $this->store->scope() . "\0" . $this->namespace . "\0" . $key;
    666             }
    667
    668             /**
    669              * @param Closure(CacheItem): mixed $compute
    670              */
+   671    27x      private function compute(string $key, Closure $compute, bool $locked, bool $early): mixed
    672             {
+   673    27x          $flight = $this->flight($key);
+   674    27x          InFlight::begin($flight);
    675
    676                 try {
+   677    27x              $item = ($this->miss)($key);
+   678    27x              $started = hrtime(true);
+   679    27x              $value = $compute($item);
+   680    27x              $seconds = (float) (hrtime(true) - $started) / 1e9;
+   681    27x              $this->write($item->set($value), $seconds);
+   682    27x              $this->dispatcher?->dispatch(new ValueComputed($this->namespace, $key, $seconds, $early));
    683
+   684    27x              return $value;
    685                 } finally {
+   686    27x              InFlight::end($flight);
    687
+   688    27x              if ($locked) {
+   689    25x                  $this->store->unlock($key);
    690                     }
    691                 }
    692             }
    693
    694             /**
    695              * @param Entry $entry
    696              */
+   697    14x      private function early(array $entry, float $beta): bool
    698             {
+   699    14x          if ($beta === INF) {
+   700     4x              return true;
    701                 }
    702
+   703    10x          $expiresAt = $entry[2] ?? null;
    704
+   705    10x          if ($expiresAt === null || $beta === 0.0) {
+   706     4x              return false;
    707                 }
    708
+   709     6x          $now = $this->now();
+   710     6x          $window = ($entry[3] ?? 0.0) * $beta;
    711
+   712     6x          if ($expiresAt - $now > $window * 40.0) {
+   713     3x              return false;
    714                 }
    715
+   716     4x          $random = $this->randomizer->getFloat(0.0, 1.0, IntervalBoundary::OpenClosed);
    717
+   718     4x          return $now - $window * log($random) >= $expiresAt;
    719             }
    720
    721             /**
    722              * @return Entry|null
    723              */
+   724   528x      private function entry(CacheItemInterface $item, float $delta): ?array
    725             {
+   726   528x          if (!$item instanceof CacheItem) {
+   727     7x              Keys::key($item->getKey());
    728
+   729     7x              return null;
    730                 }
    731
+   732   522x          $key = $item->getKey();
+   733   522x          $value = $item->get();
+   734   522x          $serialized = !Codec::plain($key, $value);
+   735   506x          $payload = $serialized ? Codec::freeze($key, $value) : $value;
+   736   496x          $expiresAt = ($this->expiry)($item);
    737
+   738   496x          if ($expiresAt === false) {
+   739   451x              $expiresAt = $this->defaultLifetime === null ? null : $this->now() + (float) $this->defaultLifetime;
    740                 }
    741
+   742   496x          $tags = $item->tags;
    743
+   744   496x          $this->onSave?->__invoke($key, $value, $item->expiresAt, $tags);
    745
+   746   496x          $versions = $tags === [] ? [] : $this->versions($tags);
    747
+   748   496x          return $versions === null ? null : self::record($payload, $serialized, $expiresAt, $delta, $versions);
    749             }
    750
    751             /**
    752              * @param array<array-key, int> $tags
    753              * @return Entry
    754              */
+   755   673x      private static function record(mixed $payload, bool $serialized, ?float $expiresAt, float $delta, array $tags): array
    756             {
+   757   673x          if ($tags !== []) {
+   758   103x              return [$payload, $serialized, $expiresAt, $delta, $tags];
    759                 }
    760
+   761   604x          if ($serialized || $expiresAt !== null || $delta !== 0.0) {
+   762   166x              return [$payload, $serialized, $expiresAt, $delta];
    763                 }
    764
+   765   460x          return [$payload];
    766             }
    767
    768             /**
    769              * @param non-empty-list<string> $tags
    770              * @return array<array-key, int>|null
    771              */
+   772   103x      private function versions(array $tags): ?array
    773             {
+   774   103x          $keys = array_map(static fn(string $tag): string => self::TAG . $tag, $tags);
+   775   103x          $found = $this->store->fetch($keys);
+   776   103x          $versions = [];
    777
+   778   103x          foreach ($keys as $index => $key) {
+   779   103x              $version = $found[$key] ?? null;
    780
+   781   103x              if (!is_int($version)) {
+   782   103x                  $fresh = $this->randomizer->getInt(1, 2 ** 62);
+   783   103x                  $version = $this->store->add($key, $fresh) ? $fresh : ($this->store->fetch([$key])[$key] ?? null);
    784                     }
    785
+   786   103x              if (!is_int($version)) {
+   787     1x                  return null;
    788                     }
    789
+   790   103x              $versions[$tags[$index]] = $version;
    791                 }
    792
+   793   103x          return $versions;
    794             }
    795
    796             /**
    797              * @param array<array-key, Entry> $entries
    798              * @return array<array-key, Entry|int>
    799              */
+   800    20x      private function counters(array $entries): array
    801             {
+   802    20x          $keys = [];
    803
+   804    20x          foreach ($entries as $entry) {
+   805    20x              foreach (array_keys($entry[4] ?? []) as $tag) {
+   806    20x                  $keys[self::TAG . $tag] = true;
    807                     }
    808                 }
    809
+   810    20x          return $this->store->fetch(array_map(strval(...), array_keys($keys)));
    811             }
    812
    813             /**
    814              * @param Entry $entry
    815              * @param array<array-key, Entry|int> $counters
    816              */
+   817    20x      private static function current(array $entry, array $counters): bool
    818             {
+   819    20x          foreach ($entry[4] ?? [] as $tag => $version) {
+   820    20x              if (($counters[self::TAG . $tag] ?? null) !== $version) {
+   821    14x                  return false;
    822                     }
    823                 }
    824
+   825    11x          return true;
    826             }
    827
    828             /**
    829              * @param array<array-key, Entry> $entries
    830              */
+   831   118x      private function persist(array $entries, Operation $operation): bool
    832             {
+   833   118x          $now = $this->now();
+   834   118x          $live = [];
+   835   118x          $dead = [];
    836
+   837   118x          foreach ($entries as $key => $entry) {
+   838   118x              $expiresAt = $entry[2] ?? null;
    839
+   840   118x              if ($expiresAt !== null && $expiresAt <= $now) {
+   841    12x                  $dead[] = (string) $key;
    842                     } else {
+   843   106x                  $live[$key] = $entry;
    844                     }
    845                 }
    846
+   847   118x          $stored = $live === [] || $this->store->store($live, $now);
+   848   118x          $deleted = $dead === [] || $this->store->delete($dead);
    849
+   850   118x          if (!$stored || !$deleted) {
+   851     2x              $this->failed(array_map(strval(...), array_keys($entries)), $operation);
    852
+   853     2x              return false;
    854                 }
    855
+   856   117x          foreach (array_keys($live) as $key) {
+   857   105x              $this->dispatcher?->dispatch(new CacheWritten($this->namespace, (string) $key));
    858                 }
    859
+   860   117x          return true;
    861             }
    862
    863             /**
    864              * @param Entry $entry
    865              */
+   866   542x      private function persistOne(string $key, array $entry, float $now, Operation $operation): bool
    867             {
+   868   542x          $expiresAt = $entry[2] ?? null;
+   869   542x          $live = $expiresAt === null || $expiresAt > $now;
    870
+   871   542x          if (!($live ? $this->store->store([$key => $entry], $now) : $this->store->delete([$key]))) {
+   872     3x              $this->failed([$key], $operation);
    873
+   874     3x              return false;
    875                 }
    876
+   877   540x          if ($live) {
+   878   540x              $this->dispatcher?->dispatch(new CacheWritten($this->namespace, $key));
    879                 }
    880
+   881   540x          return true;
    882             }
    883
    884             /**
    885              * @param list<string> $keys
    886              */
+   887    12x      private function failed(array $keys, Operation $operation): void
    888             {
+   889    12x          $this->dispatcher?->dispatch(new CacheWriteFailed($this->namespace, $keys, $operation));
    890             }
    891         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
