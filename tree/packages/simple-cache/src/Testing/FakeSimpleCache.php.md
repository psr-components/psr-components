[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [simple-cache](../../README.md) / [src](../README.md) / [Testing](README.md) / `FakeSimpleCache.php`

# `packages/simple-cache/src/Testing/FakeSimpleCache.php`

**100.0%** of lines covered: 95 of 95.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/simple-cache/src/Testing/FakeSimpleCache.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\SimpleCache\Testing;
      6
      7         use Closure;
      8         use DateInterval;
      9         use DateTimeImmutable;
     10         use Generator;
     11         use Override;
     12         use Psr\Clock\ClockInterface;
     13         use Psr\SimpleCache\CacheInterface;
     14         use PsrComponents\Cache\Testing\FakeCache;
     15         use PsrComponents\Clock\SystemClock;
     16         use PsrComponents\SimpleCache\Exceptions\InvalidKey;
     17         use PsrComponents\SimpleCache\Exceptions\ValueNotSerializable;
     18         use PsrComponents\SimpleCache\Internal\Keys;
     19         use PsrComponents\SimpleCache\Internal\Ttl;
     20         use PsrComponents\SimpleCache\SimpleCache;
     21         use PsrComponents\SimpleCache\Testing\Internal\Assertions;
     22
     23         final class FakeSimpleCache implements CacheInterface
     24         {
     25             private readonly SimpleCache $cache;
     26
     27             /** @var list<Written> */
     28             private array $written = [];
     29
     30             /** @var list<string> */
     31             private array $deleted = [];
     32
     33             private int $cleared = 0;
     34
+    35   237x      public function __construct(private readonly ClockInterface $clock = new SystemClock())
     36             {
+    37   237x          $this->cache = new SimpleCache(new FakeCache($clock));
     38             }
     39
     40             /**
     41              * @throws InvalidKey
     42              */
     43             #[Override]
+    44    47x      public function get(string $key, mixed $default = null): mixed
     45             {
+    46    47x          return $this->cache->get($key, $default);
     47             }
     48
     49             /**
     50              * @throws InvalidKey
     51              * @throws ValueNotSerializable
     52              */
     53             #[Override]
+    54    62x      public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
     55             {
+    56    62x          $result = $this->cache->set($key, $value, $ttl);
+    57    50x          $this->record($key, $value, $ttl);
     58
+    59    50x          return $result;
     60             }
     61
     62             /**
     63              * @throws InvalidKey
     64              */
     65             #[Override]
+    66    27x      public function delete(string $key): bool
     67             {
+    68    27x          $result = $this->cache->delete($key);
+    69    15x          $this->deleted[] = $key;
     70
+    71    15x          return $result;
     72             }
     73
     74             #[Override]
+    75   214x      public function clear(): bool
     76             {
+    77   214x          $result = $this->cache->clear();
+    78   214x          ++$this->cleared;
     79
+    80   214x          return $result;
     81             }
     82
     83             /**
     84              * @param iterable<mixed> $keys
     85              * @return iterable<string, mixed>
     86              * @throws InvalidKey
     87              */
     88             #[Override]
+    89    31x      public function getMultiple(iterable $keys, mixed $default = null): iterable
     90             {
+    91    31x          return $this->cache->getMultiple($keys, $default);
     92             }
     93
     94             /**
     95              * @param iterable<mixed, mixed> $values
     96              * @throws InvalidKey
     97              * @throws ValueNotSerializable
     98              */
     99             #[Override]
+   100    35x      public function setMultiple(iterable $values, int|DateInterval|null $ttl = null): bool
    101             {
+   102    35x          $entries = Keys::entries($values);
+   103    18x          $result = $this->cache->setMultiple((static function () use ($entries): Generator {
+   104    18x              foreach ($entries as [$key, $value]) {
+   105    18x                  yield $key => $value;
    106                     }
+   107    18x          })(), $ttl);
    108
+   109    17x          foreach ($entries as [$key, $value]) {
+   110    17x              $this->record($key, $value, $ttl);
    111                 }
    112
+   113    17x          return $result;
    114             }
    115
    116             /**
    117              * @param iterable<mixed> $keys
    118              * @throws InvalidKey
    119              */
    120             #[Override]
+   121    22x      public function deleteMultiple(iterable $keys): bool
    122             {
+   123    22x          $keys = Keys::list($keys);
+   124     3x          $result = $this->cache->deleteMultiple($keys);
+   125     3x          array_push($this->deleted, ...$keys);
    126
+   127     3x          return $result;
    128             }
    129
    130             /**
    131              * @throws InvalidKey
    132              */
    133             #[Override]
+   134    16x      public function has(string $key): bool
    135             {
+   136    16x          return $this->cache->has($key);
    137             }
    138
    139             /**
    140              * @return list<Written>
    141              */
+   142     3x      public function written(): array
    143             {
+   144     3x          return $this->written;
    145             }
    146
    147             /**
    148              * @return list<string>
    149              */
+   150     2x      public function deleted(): array
    151             {
+   152     2x          return $this->deleted;
    153             }
    154
+   155     2x      public function cleared(): int
    156             {
+   157     2x          return $this->cleared;
    158             }
    159
+   160     1x      public function reset(): void
    161             {
+   162     1x          $this->written = [];
+   163     1x          $this->deleted = [];
+   164     1x          $this->cleared = 0;
    165             }
    166
    167             /**
    168              * @param (Closure(Written): bool)|null $match
    169              * @throws InvalidExpectation
    170              */
+   171     9x      public function assertWritten(string $key, ?Closure $match = null, ?int $times = null): void
    172             {
+   173     9x          self::expect($times);
+   174     8x          $found = $this->count($key, $match);
+   175     7x          $described = '"' . self::line($key) . '" to be written';
+   176     7x          $matching = self::matching($match);
    177
+   178     7x          if ($times === null && $found === 0) {
+   179     3x              Assertions::fail("Expected {$described}{$matching}. " . $this->recorded());
    180                 }
    181
+   182     4x          if ($times !== null && $found !== $times) {
+   183     2x              Assertions::fail("Expected {$described} " . self::times($times) . "{$matching}, but it was written " . self::times($found) . '. ' . $this->recorded());
    184                 }
    185
+   186     2x          Assertions::pass();
    187             }
    188
    189             /**
    190              * @param (Closure(Written): bool)|null $match
    191              * @throws InvalidExpectation
    192              */
+   193     5x      public function assertNotWritten(string $key, ?Closure $match = null): void
    194             {
+   195     5x          $found = $this->count($key, $match);
    196
+   197     4x          if ($found !== 0) {
+   198     2x              Assertions::fail('Expected "' . self::line($key) . '" not to be written' . self::matching($match) . ', but it was written ' . self::times($found) . '. ' . $this->recorded());
    199                 }
    200
+   201     2x          Assertions::pass();
    202             }
    203
+   204     5x      public function assertNothingWritten(): void
    205             {
+   206     5x          if ($this->written !== []) {
+   207     1x              Assertions::fail('Expected nothing to be written. ' . $this->recorded());
    208                 }
    209
+   210     4x          Assertions::pass();
    211             }
    212
    213             /**
    214              * @throws InvalidExpectation
    215              */
+   216     9x      public function assertDeleted(string $key, ?int $times = null): void
    217             {
+   218     9x          self::expect($times);
+   219     8x          $found = count(array_keys($this->deleted, $key, true));
+   220     8x          $described = '"' . self::line($key) . '" to be deleted';
+   221     8x          $recorded = $this->deleted === [] ? 'Nothing was deleted.' : 'Deleted: ' . self::line(implode(', ', $this->deleted)) . '.';
    222
+   223     8x          if ($times === null && $found === 0) {
+   224     2x              Assertions::fail("Expected {$described}. {$recorded}");
    225                 }
    226
+   227     6x          if ($times !== null && $found !== $times) {
+   228     1x              Assertions::fail("Expected {$described} " . self::times($times) . ', but it was deleted ' . self::times($found) . ". {$recorded}");
    229                 }
    230
+   231     5x          Assertions::pass();
    232             }
    233
    234             /**
    235              * @throws InvalidExpectation
    236              */
+   237     7x      public function assertCleared(?int $times = null): void
    238             {
+   239     7x          self::expect($times);
    240
+   241     6x          if ($times === null && $this->cleared === 0) {
+   242     1x              Assertions::fail('Expected the cache to be cleared, but it was not cleared.');
    243                 }
    244
+   245     5x          if ($times !== null && $this->cleared !== $times) {
+   246     1x              Assertions::fail('Expected the cache to be cleared ' . self::times($times) . ', but it was cleared ' . self::times($this->cleared) . '.');
    247                 }
    248
+   249     4x          Assertions::pass();
    250             }
    251
+   252    65x      private function record(string $key, mixed $value, int|DateInterval|null $ttl): void
    253             {
+   254    65x          if (Ttl::past($ttl)) {
+   255     3x              $this->deleted[] = $key;
    256
+   257     3x              return;
    258                 }
    259
+   260    63x          $now = DateTimeImmutable::createFromInterface($this->clock->now());
+   261    63x          $expiresAt = match (true) {
+   262    60x              $ttl === null => null,
+   263    16x              $ttl instanceof DateInterval => $now->add($ttl),
+   264    16x              default => $now->modify("+{$ttl} seconds"),
    265                 };
    266
+   267    63x          $this->written[] = new Written($key, is_object($value) || is_array($value) ? unserialize(serialize($value)) : $value, $expiresAt);
    268             }
    269
    270             /**
    271              * @param (Closure(Written): bool)|null $match
    272              */
+   273    12x      private function count(string $key, ?Closure $match): int
    274             {
+   275    12x          $found = 0;
    276
+   277    12x          foreach ($this->written as $written) {
+   278    10x              if ($written->key === $key && (!$match instanceof Closure || self::matches($match, $written))) {
+   279     6x                  ++$found;
    280                     }
    281                 }
    282
+   283    10x          return $found;
    284             }
    285
    286             /**
    287              * @param Closure(Written): mixed $match
    288              */
+   289     7x      private static function matches(Closure $match, Written $written): bool
    290             {
+   291     7x          $result = $match($written);
    292
+   293     7x          if (!is_bool($result)) {
+   294     2x              throw new InvalidExpectation('match', 'The match callback must return true or false; it returned ' . get_debug_type($result) . '.');
    295                 }
    296
+   297     5x          return $result;
    298             }
    299
+   300     9x      private static function matching(?Closure $match): string
    301             {
+   302     9x          return $match instanceof Closure ? ' matching the given callback' : '';
    303             }
    304
+   305    20x      private static function expect(?int $times): void
    306             {
+   307    20x          if ($times !== null && $times < 0) {
+   308     3x              throw new InvalidExpectation('times', "The expected number of times must be zero or greater; got {$times}.");
    309                 }
    310             }
    311
+   312     8x      private function recorded(): string
    313             {
+   314     8x          if ($this->written === []) {
+   315     1x              return 'Nothing was written.';
    316                 }
    317
+   318     7x          $lines = array_map(static fn(Written $written): string => self::line('- ' . $written->key . ' => ' . self::describe($written->value) . ($written->expiresAt instanceof DateTimeImmutable ? ' (expires ' . $written->expiresAt->format(DATE_ATOM) . ')' : '')), $this->written);
    319
+   320     7x          return "Written:\n" . implode("\n", $lines);
    321             }
    322
+   323     7x      private static function describe(mixed $value): string
    324             {
+   325     7x          if (is_array($value)) {
+   326     7x              $parts = [];
    327
+   328     7x              foreach ($value as $key => $item) {
+   329     7x                  $parts[] = var_export($key, true) . ' => ' . self::describe($item);
    330                     }
    331
+   332     7x              return '[' . implode(', ', $parts) . ']';
    333                 }
    334
+   335     7x          return is_object($value) ? 'object(' . $value::class . ')' : var_export($value, true);
    336             }
    337
+   338     6x      private static function times(int $count): string
    339             {
+   340     6x          return $count === 1 ? '1 time' : "{$count} times";
    341             }
    342
+   343    17x      private static function line(string $text): string
    344             {
+   345    17x          return addcslashes($text, "\0..\37\177");
    346             }
    347         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
