[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [cache](../../README.md) / [src](../README.md) / [Internal](README.md) / `Core.php`

# `packages/cache/src/Internal/Core.php`

**100.0%** of lines covered: 322 of 322.

[View on GitHub](https://github.com/psr-components/psr-components/blob/63462f3430b145637ef487b8636771a83232d3c6/packages/cache/src/Internal/Core.php) at `63462f3`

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
+    60  1852x      public function __construct(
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
+    72  1852x              Keys::namespace($namespace);
+    73     1x          } catch (InvalidKey $error) {
+    74     1x              throw new InvalidOption('namespace', sprintf('"%s" %s; use letters, digits, dots and dashes, such as "my-sdk"', addcslashes($namespace, "\0..\37\177"), $error->reason));
     75                 }
     76
+    77  1851x          if ($defaultLifetime !== null && $defaultLifetime < 1) {
+    78     2x              throw new InvalidOption('defaultLifetime', sprintf('must be 1 or more seconds; got %d. Pass null for no expiry', $defaultLifetime));
     79                 }
     80
+    81  1849x          if (!is_finite($lockTimeout) || $lockTimeout <= 0.0) {
+    82     2x              throw new InvalidOption('lockTimeout', sprintf('must be a finite number of seconds greater than 0; got %s. Pass a number of seconds, such as 10', is_nan($lockTimeout) ? 'NAN' : (string) $lockTimeout));
     83                 }
     84
+    85  1847x          $this->system = $clock instanceof SystemClock;
+    86  1847x          [$this->miss, $this->hit, $this->expiry, $this->plain] = Items::factory($clock, $defaultLifetime);
+    87  1847x          $this->exact = $store instanceof MemoryStore;
     88             }
     89
+    90   282x      public function __destruct()
     91             {
+    92   282x          $this->commit();
     93             }
     94
+    95   186x      public function fetch(string $key, mixed $default = null): mixed
     96             {
+    97   186x          if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
+    98     8x              throw Keys::invalid($key);
     99                 }
    100
+   101   178x          $value = null;
+   102   178x          $entry = $this->lookup($key, $value);
    103
+   104   178x          if ($this->dispatcher instanceof EventDispatcherInterface) {
+   105     6x              $this->observe($key, $entry !== null);
    106                 }
    107
+   108   178x          return $entry === null ? $default : $value;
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
+   137   264x      public function put(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    138             {
+   139   264x          if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
+   140     8x              throw Keys::invalid($key);
    141                 }
    142
+   143   260x          if (!$this->onSave instanceof Closure && !$ttl instanceof DateInterval) {
+   144   186x              if ($ttl !== null && $ttl <= 0) {
+   145    12x                  return $this->deleteItems([$key]);
    146                     }
    147
+   148   186x              $serialized = !Codec::plain($key, $value);
+   149   186x              $payload = $serialized ? Codec::freeze($key, $value) : $value;
+   150   182x              $now = $this->now();
+   151   182x              $lifetime = $ttl ?? $this->defaultLifetime;
+   152   182x              unset($this->deferred[$key]);
    153
+   154   182x              return $this->persistOne($key, self::record($payload, $serialized, $lifetime === null ? null : $now + (float) $lifetime, 0.0, []), $now, Operation::Save);
    155                 }
    156
+   157    90x          if ($ttl === null) {
+   158    68x              return $this->write(($this->miss)($key)->set($value), 0.0);
    159                 }
    160
+   161    41x          $now = DateTimeImmutable::createFromInterface($this->clock->now());
+   162    41x          $until = $ttl instanceof DateInterval ? $now->add($ttl) : $now->modify("+{$ttl} seconds");
    163
+   164    41x          if ($until <= $now) {
+   165    12x              return $this->deleteItems([$key]);
    166                 }
    167
+   168    29x          return $this->write(($this->miss)($key)->set($value)->expiresAt($until), 0.0);
    169             }
    170
+   171   519x      public function getItem(string $key): CacheItem
    172             {
+   173   519x          if ($this->exact) {
+   174   256x              $entry = $this->deferred[$key] ?? $this->store->one($key);
    175
+   176   256x              if (is_array($entry) && !$this->dispatcher instanceof EventDispatcherInterface && !isset($entry[4]) && !($entry[1] ?? false)) {
+   177    81x                  $expiresAt = $entry[2] ?? null;
    178
+   179    81x                  if ($expiresAt === null) {
+   180    73x                      return ($this->plain)($key, $entry[0]);
    181                         }
    182
+   183    10x                  if ($expiresAt > ($this->system ? microtime(true) : (float) $this->clock->now()->format('U.u'))) {
+   184     8x                      return ($this->hit)($key, $entry[0], $expiresAt, []);
    185                         }
    186                     }
    187
+   188   253x              if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
+   189    23x                  throw Keys::invalid($key);
    190                     }
    191                 } else {
+   192   263x              if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
+   193    22x                  throw Keys::invalid($key);
    194                     }
    195
+   196   241x              $entry = $this->deferred[$key] ?? $this->store->one($key);
    197                 }
+   198   472x          $value = null;
    199
+   200   472x          if (is_array($entry)) {
+   201   171x              $expiresAt = $entry[2] ?? null;
    202
+   203   171x              if (($expiresAt !== null && $expiresAt <= ($this->system ? microtime(true) : (float) $this->clock->now()->format('U.u'))) || (($entry[4] ?? []) !== [] && !$this->tagged($entry))) {
+   204    33x                  $entry = null;
+   205   155x              } elseif (!($entry[1] ?? false)) {
+   206    83x                  $value = $entry[0];
    207                     } else {
+   208    81x                  $ok = false;
+   209    81x                  $value = Codec::thaw($entry[0], $ok);
+   210    81x                  $entry = $ok ? $entry : null;
    211                     }
    212                 } else {
+   213   465x              $entry = null;
    214                 }
    215
+   216   472x          if ($this->dispatcher instanceof EventDispatcherInterface) {
+   217    10x              $this->observe($key, $entry !== null);
    218                 }
    219
+   220   472x          return $entry === null ? ($this->miss)($key) : ($this->hit)($key, $value, $entry[2] ?? null, $entry[4] ?? []);
    221             }
    222
    223             /**
    224              * @param array<array-key, string> $keys
    225              * @return iterable<string, CacheItem>
    226              */
+   227   124x      public function getItems(array $keys): iterable
    228             {
+   229   124x          $keys = self::keys($keys);
+   230    32x          $items = $keys === [] ? [] : $this->read($keys);
    231
+   232    32x          return (static function () use ($keys, $items): iterable {
+   233    29x              foreach ($keys as $key) {
+   234    25x                  yield $key => $items[$key];
    235                     }
+   236    32x          })();
    237             }
    238
+   239   242x      public function hasItem(string $key): bool
    240             {
+   241   242x          $value = null;
    242
+   243   242x          return $this->lookup(Keys::key($key), $value) !== null;
    244             }
    245
+   246  1565x      public function clear(): bool
    247             {
+   248  1565x          $this->deferred = [];
    249
+   250  1565x          if ($this->store->clear()) {
+   251  1563x              return true;
    252                 }
    253
+   254     2x          $this->failed([], Operation::Clear);
    255
+   256     2x          return false;
    257             }
    258
+   259    96x      public function deleteItem(string $key): bool
    260             {
+   261    96x          return $this->deleteItems([$key]);
    262             }
    263
    264             /**
    265              * @param array<array-key, string> $keys
    266              */
+   267   230x      public function deleteItems(array $keys): bool
    268             {
+   269   230x          $keys = self::keys($keys);
    270
+   271    94x          foreach ($keys as $key) {
+   272    94x              unset($this->deferred[$key]);
    273                 }
    274
+   275    94x          if ($keys === [] || $this->store->delete($keys)) {
+   276    92x              return true;
    277                 }
    278
+   279     2x          $this->failed($keys, Operation::Delete);
    280
+   281     2x          return false;
    282             }
    283
+   284   321x      public function save(CacheItemInterface $item): bool
    285             {
+   286   321x          return $this->write($item, 0.0);
    287             }
    288
+   289   428x      private function write(CacheItemInterface $item, float $delta): bool
    290             {
+   291   428x          $key = $item->getKey();
+   292   428x          $entry = $this->entry($item, $delta);
+   293   402x          unset($this->deferred[$key]);
    294
+   295   402x          if ($entry === null) {
+   296     8x              $this->failed([$key], Operation::Save);
    297
+   298     8x              return false;
    299                 }
    300
+   301   396x          return $this->persistOne($key, $entry, $this->now(), Operation::Save);
    302             }
    303
+   304   144x      public function saveDeferred(CacheItemInterface $item): bool
    305             {
+   306   144x          $key = $item->getKey();
+   307   144x          $entry = $this->entry($item, 0.0);
    308
+   309   120x          if ($entry === null) {
+   310     8x              unset($this->deferred[$key]);
+   311     8x              $this->failed([$key], Operation::Save);
    312
+   313     8x              return false;
    314                 }
    315
+   316   112x          $this->deferred[$key] = $entry;
    317
+   318   112x          return true;
    319             }
    320
+   321   334x      public function commit(): bool
    322             {
+   323   334x          if ($this->deferred === []) {
+   324   294x              return true;
    325                 }
    326
+   327    58x          $entries = $this->deferred;
+   328    58x          $this->deferred = [];
    329
+   330    58x          return $this->persist($entries, Operation::Commit);
    331             }
    332
    333             /**
    334              * @param Closure(CacheItem): mixed $compute
    335              * @throws InvalidBeta
    336              */
+   337    41x      public function get(string $key, Closure $compute, float $beta = 1.0): mixed
    338             {
+   339    41x          if (is_nan($beta) || $beta < 0.0) {
+   340     2x              throw new InvalidBeta($beta);
    341                 }
    342
+   343    39x          if ($key === '' || strpbrk($key, Keys::RESERVED) !== false) {
+   344     4x              throw Keys::invalid($key);
    345                 }
    346
+   347    35x          $value = null;
+   348    35x          $entry = $this->lookup($key, $value);
    349
+   350    35x          if ($this->dispatcher instanceof EventDispatcherInterface) {
+   351     1x              $this->observe($key, $entry !== null);
    352                 }
    353
+   354    35x          if ($entry !== null) {
+   355    21x              if ((!isset($entry[2]) && $beta !== INF) || !$this->early($entry, $beta) || InFlight::busy($this->flight($key)) || !$this->store->lock($key)) {
+   356    16x                  return $value;
    357                     }
    358
+   359     6x              return $this->compute($key, $compute, true, true);
    360                 }
    361
+   362    25x          $deadline = null;
+   363    25x          $flight = $this->flight($key);
    364
+   365    25x          while (true) {
+   366    25x              $busy = InFlight::busy($flight);
    367
+   368    25x              if ($busy && !InFlight::waitable($flight)) {
+   369     2x                  return $this->compute($key, $compute, false, false);
    370                     }
    371
+   372    25x              if (!$busy && $this->store->lock($key)) {
+   373    22x                  if ($this->lookup($key, $value) !== null) {
+   374     1x                      $this->store->unlock($key);
    375
+   376     1x                      return $value;
    377                         }
    378
+   379    21x                  return $this->compute($key, $compute, true, false);
    380                     }
    381
+   382     6x              $deadline ??= $this->clock->now()->modify(sprintf('+%d microseconds', (int) round($this->lockTimeout * 1_000_000.0)));
    383
+   384     6x              if ($this->clock->now() >= $deadline || !Waiting::wait($this->clock, 0.01)) {
+   385     3x                  return $this->compute($key, $compute, false, false);
    386                     }
    387
+   388     5x              if ($this->lookup($key, $value) !== null) {
+   389     3x                  return $value;
    390                     }
    391                 }
    392             }
    393
+   394    83x      public function invalidateTags(string ...$tags): bool
    395             {
+   396    83x          $tags = array_values($tags);
    397
+   398    83x          foreach ($tags as $tag) {
+   399    83x              Keys::tag($tag);
    400                 }
    401
+   402    79x          $failed = false;
    403
+   404    79x          foreach ($tags as $tag) {
+   405    79x              $key = self::TAG . $tag;
+   406    79x              $failed = !$this->bump($key) || $failed;
    407                 }
    408
+   409    79x          if ($failed) {
+   410     1x              $this->failed([], Operation::InvalidateTags);
    411
+   412     1x              return false;
    413                 }
    414
+   415    79x          $this->onInvalidate?->__invoke($tags);
+   416    79x          $this->dispatcher?->dispatch(new TagsInvalidated($this->namespace, $tags));
    417
+   418    79x          return true;
    419             }
    420
+   421    79x      private function bump(string $key): bool
    422             {
+   423    79x          return array_any([1, 2], fn(int $ignored): bool => $this->store->increment($key) !== null || !isset($this->store->fetch([$key])[$key]));
    424             }
    425
    426             /**
    427              * @param array<array-key, mixed> $keys
    428              * @return list<string>
    429              */
+   430   383x      private static function keys(array $keys): array
    431             {
+   432   383x          $valid = [];
    433
+   434   383x          foreach ($keys as $key) {
+   435   379x              if (!is_string($key)) {
+   436    76x                  Keys::each($valid);
    437
+   438    76x                  throw Keys::type($key);
    439                     }
    440
+   441   379x              $valid[] = $key;
    442                 }
    443
+   444   311x          if (in_array('', $valid, true) || strpbrk(implode('', $valid), Keys::RESERVED) !== false) {
+   445   135x              Keys::each($valid);
    446                 }
    447
+   448   179x          return $valid;
    449             }
    450
    451             /**
    452              * @param list<string> $keys
    453              * @return array<array-key, CacheItem>
    454              */
+   455    28x      private function read(array $keys): array
    456             {
+   457    28x          $values = [];
+   458    28x          $entries = $this->load($keys, $values);
+   459    28x          $items = [];
    460
+   461    28x          foreach ($keys as $key) {
+   462    28x              $entry = $entries[$key] ?? null;
+   463    28x              $items[$key] = $entry === null ? ($this->miss)($key) : $this->item($key, $entry, $values[$key]);
    464
+   465    28x              if ($this->dispatcher instanceof EventDispatcherInterface) {
+   466     3x                  $this->observe($key, $entry !== null);
    467                     }
    468                 }
    469
+   470    28x          return $items;
    471             }
    472
    473             /**
    474              * @param list<string> $keys
    475              * @param array<array-key, mixed> $values
    476              * @param-out array<array-key, mixed> $values
    477              * @return array<array-key, Entry>
    478              */
+   479    85x      private function load(array $keys, array &$values): array
    480             {
+   481    85x          if ($this->deferred === []) {
+   482    78x              $found = $this->store->fetch($keys);
    483                 } else {
+   484     7x              $found = [];
+   485     7x              $fetch = [];
    486
+   487     7x              foreach ($keys as $key) {
+   488     7x                  if (isset($this->deferred[$key])) {
+   489     7x                      $found[$key] = $this->deferred[$key];
    490                         } else {
+   491     7x                      $fetch[] = $key;
    492                         }
    493                     }
    494
+   495     7x              if ($fetch !== []) {
+   496     7x                  $found += $this->store->fetch($fetch);
    497                     }
    498                 }
    499
+   500    85x          $entries = [];
+   501    85x          $tagged = false;
    502
+   503    85x          foreach ($found as $key => $entry) {
+   504    69x              if (is_array($entry)) {
+   505    69x                  $entries[$key] = $entry;
+   506    69x                  $tagged = $tagged || ($entry[4] ?? []) !== [];
    507                     }
    508                 }
    509
+   510    85x          $counters = $tagged ? $this->counters($entries) : [];
+   511    85x          $now = null;
+   512    85x          $hits = [];
    513
+   514    85x          foreach ($entries as $key => $entry) {
+   515    69x              $expiresAt = $entry[2] ?? null;
    516
+   517    69x              if ($expiresAt !== null && $expiresAt <= ($now ??= $this->now())) {
+   518     5x                  continue;
    519                     }
    520
+   521    68x              if (($entry[4] ?? []) !== [] && !self::current($entry, $counters)) {
+   522     1x                  continue;
    523                     }
    524
+   525    68x              if (!($entry[1] ?? false)) {
+   526    51x                  $values[$key] = $entry[0];
+   527    51x                  $hits[$key] = $entry;
    528
+   529    51x                  continue;
    530                     }
    531
+   532    19x              $ok = false;
+   533    19x              $value = Codec::thaw($entry[0], $ok);
    534
+   535    19x              if ($ok) {
+   536    19x                  $values[$key] = $value;
+   537    19x                  $hits[$key] = $entry;
    538                     }
    539                 }
    540
+   541    85x          return $hits;
    542             }
    543
    544             /**
    545              * @param-out mixed $value
    546              * @return Entry|null
    547              */
+   548   390x      private function lookup(string $key, mixed &$value): ?array
    549             {
+   550   390x          $entry = $this->deferred[$key] ?? $this->store->one($key);
    551
+   552   390x          if (!is_array($entry)) {
+   553   178x              return null;
    554                 }
    555
+   556   271x          $expiresAt = $entry[2] ?? null;
    557
+   558   271x          if ($expiresAt !== null && $expiresAt <= $this->now()) {
+   559    40x              return null;
    560                 }
    561
+   562   256x          if (($entry[4] ?? []) !== [] && !$this->tagged($entry)) {
+   563    39x              return null;
    564                 }
    565
+   566   243x          if (!($entry[1] ?? false)) {
+   567   183x              $value = $entry[0];
    568
+   569   183x              return $entry;
    570                 }
    571
+   572    61x          $ok = false;
+   573    61x          $value = Codec::thaw($entry[0], $ok);
    574
+   575    61x          return $ok ? $entry : null;
    576             }
    577
    578             /**
    579              * @param Entry $entry
    580              */
+   581    82x      private function tagged(array $entry): bool
    582             {
+   583    82x          $tags = $entry[4] ?? [];
    584
+   585    82x          if (count($tags) === 1) {
+   586    73x              $tag = array_key_first($tags);
    587
+   588    73x              return $this->store->one(self::TAG . $tag) === $tags[$tag];
    589                 }
    590
+   591    18x          return self::current($entry, $this->counters([$entry]));
    592             }
    593
+   594   622x      private function now(): float
    595             {
+   596   622x          return $this->system ? microtime(true) : (float) $this->clock->now()->format('U.u');
    597             }
    598
    599             /**
    600              * @param Entry $entry
    601              */
+   602    12x      private function item(string $key, array $entry, mixed $value): CacheItem
    603             {
+   604    12x          return ($this->hit)($key, $value, $entry[2] ?? null, $entry[4] ?? []);
    605             }
    606
+   607    14x      private function observe(string $key, bool $hit): void
    608             {
+   609    14x          $this->dispatcher?->dispatch($hit ? new CacheHit($this->namespace, $key) : new CacheMiss($this->namespace, $key));
    610             }
    611
+   612    30x      private function flight(string $key): string
    613             {
+   614    30x          return $this->store->scope() . "\0" . $this->namespace . "\0" . $key;
    615             }
    616
    617             /**
    618              * @param Closure(CacheItem): mixed $compute
    619              */
+   620    27x      private function compute(string $key, Closure $compute, bool $locked, bool $early): mixed
    621             {
+   622    27x          $flight = $this->flight($key);
+   623    27x          InFlight::begin($flight);
    624
    625                 try {
+   626    27x              $item = ($this->miss)($key);
+   627    27x              $started = hrtime(true);
+   628    27x              $value = $compute($item);
+   629    27x              $seconds = (float) (hrtime(true) - $started) / 1e9;
+   630    27x              $this->write($item->set($value), $seconds);
+   631    27x              $this->dispatcher?->dispatch(new ValueComputed($this->namespace, $key, $seconds, $early));
    632
+   633    27x              return $value;
    634                 } finally {
+   635    27x              InFlight::end($flight);
    636
+   637    27x              if ($locked) {
+   638    25x                  $this->store->unlock($key);
    639                     }
    640                 }
    641             }
    642
    643             /**
    644              * @param Entry $entry
    645              */
+   646    14x      private function early(array $entry, float $beta): bool
    647             {
+   648    14x          if ($beta === INF) {
+   649     4x              return true;
    650                 }
    651
+   652    10x          $expiresAt = $entry[2] ?? null;
    653
+   654    10x          if ($expiresAt === null || $beta === 0.0) {
+   655     4x              return false;
    656                 }
    657
+   658     6x          $now = $this->now();
+   659     6x          $window = ($entry[3] ?? 0.0) * $beta;
    660
+   661     6x          if ($expiresAt - $now > $window * 40.0) {
+   662     3x              return false;
    663                 }
    664
+   665     4x          $random = $this->randomizer->getFloat(0.0, 1.0, IntervalBoundary::OpenClosed);
    666
+   667     4x          return $now - $window * log($random) >= $expiresAt;
    668             }
    669
    670             /**
    671              * @return Entry|null
    672              */
+   673   510x      private function entry(CacheItemInterface $item, float $delta): ?array
    674             {
+   675   510x          if (!$item instanceof CacheItem) {
+   676     7x              Keys::key($item->getKey());
    677
+   678     7x              return null;
    679                 }
    680
+   681   504x          $key = $item->getKey();
+   682   504x          $value = $item->get();
+   683   504x          $serialized = !Codec::plain($key, $value);
+   684   488x          $payload = $serialized ? Codec::freeze($key, $value) : $value;
+   685   478x          $expiresAt = ($this->expiry)($item);
    686
+   687   478x          if ($expiresAt === false) {
+   688   430x              $expiresAt = $this->defaultLifetime === null ? null : $this->now() + (float) $this->defaultLifetime;
    689                 }
    690
+   691   478x          $tags = $item->tags;
    692
+   693   478x          $this->onSave?->__invoke($key, $value, $item->expiresAt, $tags);
    694
+   695   478x          $versions = $tags === [] ? [] : $this->versions($tags);
    696
+   697   478x          return $versions === null ? null : self::record($payload, $serialized, $expiresAt, $delta, $versions);
    698             }
    699
    700             /**
    701              * @param array<array-key, int> $tags
    702              * @return Entry
    703              */
+   704   632x      private static function record(mixed $payload, bool $serialized, ?float $expiresAt, float $delta, array $tags): array
    705             {
+   706   632x          if ($tags !== []) {
+   707   103x              return [$payload, $serialized, $expiresAt, $delta, $tags];
    708                 }
    709
+   710   563x          if ($serialized || $expiresAt !== null || $delta !== 0.0) {
+   711   158x              return [$payload, $serialized, $expiresAt, $delta];
    712                 }
    713
+   714   423x          return [$payload];
    715             }
    716
    717             /**
    718              * @param non-empty-list<string> $tags
    719              * @return array<array-key, int>|null
    720              */
+   721   103x      private function versions(array $tags): ?array
    722             {
+   723   103x          $keys = array_map(static fn(string $tag): string => self::TAG . $tag, $tags);
+   724   103x          $found = $this->store->fetch($keys);
+   725   103x          $versions = [];
    726
+   727   103x          foreach ($keys as $index => $key) {
+   728   103x              $version = $found[$key] ?? null;
    729
+   730   103x              if (!is_int($version)) {
+   731   103x                  $fresh = $this->randomizer->getInt(1, 2 ** 62);
+   732   103x                  $version = $this->store->add($key, $fresh) ? $fresh : ($this->store->fetch([$key])[$key] ?? null);
    733                     }
    734
+   735   103x              if (!is_int($version)) {
+   736     1x                  return null;
    737                     }
    738
+   739   103x              $versions[$tags[$index]] = $version;
    740                 }
    741
+   742   103x          return $versions;
    743             }
    744
    745             /**
    746              * @param array<array-key, Entry> $entries
    747              * @return array<array-key, Entry|int>
    748              */
+   749    20x      private function counters(array $entries): array
    750             {
+   751    20x          $keys = [];
    752
+   753    20x          foreach ($entries as $entry) {
+   754    20x              foreach (array_keys($entry[4] ?? []) as $tag) {
+   755    20x                  $keys[self::TAG . $tag] = true;
    756                     }
    757                 }
    758
+   759    20x          return $this->store->fetch(array_map(strval(...), array_keys($keys)));
    760             }
    761
    762             /**
    763              * @param Entry $entry
    764              * @param array<array-key, Entry|int> $counters
    765              */
+   766    20x      private static function current(array $entry, array $counters): bool
    767             {
+   768    20x          foreach ($entry[4] ?? [] as $tag => $version) {
+   769    20x              if (($counters[self::TAG . $tag] ?? null) !== $version) {
+   770    14x                  return false;
    771                     }
    772                 }
    773
+   774    11x          return true;
    775             }
    776
    777             /**
    778              * @param array<array-key, Entry> $entries
    779              */
+   780    58x      private function persist(array $entries, Operation $operation): bool
    781             {
+   782    58x          $now = $this->now();
+   783    58x          $live = [];
+   784    58x          $dead = [];
    785
+   786    58x          foreach ($entries as $key => $entry) {
+   787    58x              $expiresAt = $entry[2] ?? null;
    788
+   789    58x              if ($expiresAt !== null && $expiresAt <= $now) {
+   790    12x                  $dead[] = (string) $key;
    791                     } else {
+   792    46x                  $live[$key] = $entry;
    793                     }
    794                 }
    795
+   796    58x          $stored = $live === [] || $this->store->store($live, $now);
+   797    58x          $deleted = $dead === [] || $this->store->delete($dead);
    798
+   799    58x          if (!$stored || !$deleted) {
+   800     1x              $this->failed(array_map(strval(...), array_keys($entries)), $operation);
    801
+   802     1x              return false;
    803                 }
    804
+   805    57x          foreach (array_keys($live) as $key) {
+   806    45x              $this->dispatcher?->dispatch(new CacheWritten($this->namespace, (string) $key));
    807                 }
    808
+   809    57x          return true;
    810             }
    811
    812             /**
    813              * @param Entry $entry
    814              */
+   815   568x      private function persistOne(string $key, array $entry, float $now, Operation $operation): bool
    816             {
+   817   568x          $expiresAt = $entry[2] ?? null;
+   818   568x          $live = $expiresAt === null || $expiresAt > $now;
    819
+   820   568x          if (!($live ? $this->store->store([$key => $entry], $now) : $this->store->delete([$key]))) {
+   821     3x              $this->failed([$key], $operation);
    822
+   823     3x              return false;
    824                 }
    825
+   826   566x          if ($live) {
+   827   566x              $this->dispatcher?->dispatch(new CacheWritten($this->namespace, $key));
    828                 }
    829
+   830   566x          return true;
    831             }
    832
    833             /**
    834              * @param list<string> $keys
    835              */
+   836    11x      private function failed(array $keys, Operation $operation): void
    837             {
+   838    11x          $this->dispatcher?->dispatch(new CacheWriteFailed($this->namespace, $keys, $operation));
    839             }
    840         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
