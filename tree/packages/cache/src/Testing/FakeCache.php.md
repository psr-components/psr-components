[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [cache](../../README.md) / [src](../README.md) / [Testing](README.md) / `FakeCache.php`

# `packages/cache/src/Testing/FakeCache.php`

**100.0%** of lines covered: 75 of 75.

[View on GitHub](https://github.com/psr-components/psr-components/blob/63462f3430b145637ef487b8636771a83232d3c6/packages/cache/src/Testing/FakeCache.php) at `63462f3`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Cache\Testing;
      6
      7         use Closure;
      8         use DateTimeImmutable;
      9         use Psr\Clock\ClockInterface;
     10         use PsrComponents\Cache\Cache;
     11         use PsrComponents\Cache\Internal\Core;
     12         use PsrComponents\Cache\Internal\Delegates;
     13         use PsrComponents\Cache\Internal\MemoryStore;
     14         use PsrComponents\Cache\Testing\Internal\Assertions;
     15         use PsrComponents\Clock\SystemClock;
     16         use Random\Randomizer;
     17
     18         final class FakeCache implements Cache
     19         {
     20             use Delegates;
     21
     22             /** @var list<Cached> */
     23             private array $cached = [];
     24
     25             /** @var list<string> */
     26             private array $invalidated = [];
     27
+    28   452x      public function __construct(ClockInterface $clock = new SystemClock(), Randomizer $randomizer = new Randomizer())
     29             {
+    30   452x          $this->core = new Core(
+    31   452x              new MemoryStore(),
+    32   452x              '',
+    33   452x              null,
+    34   452x              10.0,
+    35   452x              $clock,
+    36   452x              null,
+    37   452x              $randomizer,
+    38   452x              function (string $key, mixed $value, ?DateTimeImmutable $expiresAt, array $tags): void {
+    39   154x                  $this->cached[] = new Cached($key, is_object($value) || is_array($value) ? unserialize(serialize($value)) : $value, $expiresAt, $tags);
+    40   452x              },
+    41   452x              function (array $tags): void {
+    42    18x                  array_push($this->invalidated, ...$tags);
+    43   452x              },
+    44   452x          );
     45             }
     46
     47             /**
     48              * @return list<Cached>
     49              */
+    50     3x      public function cached(): array
     51             {
+    52     3x          return $this->cached;
     53             }
     54
     55             /**
     56              * @return list<string>
     57              */
+    58     1x      public function invalidated(): array
     59             {
+    60     1x          return $this->invalidated;
     61             }
     62
+    63     2x      public function reset(): void
     64             {
+    65     2x          $this->cached = [];
+    66     2x          $this->invalidated = [];
     67             }
     68
     69             /**
     70              * @param (Closure(Cached): bool)|null $match
     71              * @throws InvalidExpectation
     72              */
+    73     4x      public function assertCached(string $key, ?Closure $match = null, ?int $times = null): void
     74             {
+    75     4x          self::expect($times);
+    76     4x          $found = $this->count($key, $match);
+    77     3x          $described = '"' . self::line($key) . '" to be cached';
+    78     3x          $matching = self::matching($match);
     79
+    80     3x          if ($times === null && $found === 0) {
+    81     1x              Assertions::fail("Expected {$described}{$matching}. " . $this->recorded());
     82                 }
     83
+    84     3x          if ($times !== null && $found !== $times) {
+    85     1x              Assertions::fail("Expected {$described} " . self::times($times) . "{$matching}, but it was cached " . self::times($found) . '. ' . $this->recorded());
     86                 }
     87
+    88     3x          Assertions::pass();
     89             }
     90
     91             /**
     92              * @param (Closure(Cached): bool)|null $match
     93              * @throws InvalidExpectation
     94              */
+    95     4x      public function assertNotCached(string $key, ?Closure $match = null): void
     96             {
+    97     4x          $found = $this->count($key, $match);
     98
+    99     3x          if ($found !== 0) {
+   100     1x              Assertions::fail('Expected "' . self::line($key) . '" not to be cached' . self::matching($match) . ', but it was cached ' . self::times($found) . '. ' . $this->recorded());
    101                 }
    102
+   103     3x          Assertions::pass();
    104             }
    105
+   106     4x      public function assertNothingCached(): void
    107             {
+   108     4x          if ($this->cached !== []) {
+   109     2x              Assertions::fail('Expected nothing to be cached. ' . $this->recorded());
    110                 }
    111
+   112     2x          Assertions::pass();
    113             }
    114
    115             /**
    116              * @throws InvalidExpectation
    117              */
+   118     2x      public function assertInvalidated(string $tag, ?int $times = null): void
    119             {
+   120     2x          self::expect($times);
+   121     1x          $found = count(array_keys($this->invalidated, $tag, true));
+   122     1x          $described = 'the tag "' . self::line($tag) . '" to be invalidated';
+   123     1x          $recorded = $this->invalidated === [] ? 'No tags were invalidated.' : 'Invalidated: ' . self::line(implode(', ', $this->invalidated)) . '.';
    124
+   125     1x          if ($times === null && $found === 0) {
+   126     1x              Assertions::fail("Expected {$described}. {$recorded}");
    127                 }
    128
+   129     1x          if ($times !== null && $found !== $times) {
+   130     1x              Assertions::fail("Expected {$described} " . self::times($times) . ', but it was invalidated ' . self::times($found) . ". {$recorded}");
    131                 }
    132
+   133     1x          Assertions::pass();
    134             }
    135
    136             /**
    137              * @param (Closure(Cached): bool)|null $match
    138              */
+   139     5x      private function count(string $key, ?Closure $match): int
    140             {
+   141     5x          $found = 0;
    142
+   143     5x          foreach ($this->cached as $cached) {
+   144     4x              if ($cached->key === $key && (!$match instanceof Closure || self::matches($match, $cached))) {
+   145     3x                  ++$found;
    146                     }
    147                 }
    148
+   149     4x          return $found;
    150             }
    151
    152             /**
    153              * @param Closure(Cached): mixed $match
    154              */
+   155     4x      private static function matches(Closure $match, Cached $cached): bool
    156             {
+   157     4x          $result = $match($cached);
    158
+   159     4x          if (!is_bool($result)) {
+   160     1x              throw new InvalidExpectation('match', 'The match callback must return true or false; it returned ' . get_debug_type($result) . '.');
    161                 }
    162
+   163     3x          return $result;
    164             }
    165
+   166     3x      private static function matching(?Closure $match): string
    167             {
+   168     3x          return $match instanceof Closure ? ' matching the given callback' : '';
    169             }
    170
+   171     5x      private static function expect(?int $times): void
    172             {
+   173     5x          if ($times !== null && $times < 0) {
+   174     1x              throw new InvalidExpectation('times', "The expected number of times must be zero or greater; got {$times}.");
    175                 }
    176             }
    177
+   178     2x      private function recorded(): string
    179             {
+   180     2x          if ($this->cached === []) {
+   181     1x              return 'Nothing was cached.';
    182                 }
    183
+   184     2x          $lines = array_map(static function (Cached $cached): string {
+   185     2x              $notes = [];
    186
+   187     2x              if ($cached->tags !== []) {
+   188     1x                  $notes[] = 'tags: ' . implode(', ', $cached->tags);
    189                     }
    190
+   191     2x              if ($cached->expiresAt instanceof DateTimeImmutable) {
+   192     1x                  $notes[] = 'expires ' . $cached->expiresAt->format(DATE_ATOM);
    193                     }
    194
+   195     2x              return self::line('- ' . $cached->key . ' => ' . self::describe($cached->value) . ($notes === [] ? '' : ' (' . implode('; ', $notes) . ')'));
+   196     2x          }, $this->cached);
    197
+   198     2x          return "Cached:\n" . implode("\n", $lines);
    199             }
    200
+   201     2x      private static function describe(mixed $value): string
    202             {
+   203     2x          if (is_array($value)) {
+   204     1x              $parts = [];
    205
+   206     1x              foreach ($value as $key => $item) {
+   207     1x                  $parts[] = var_export($key, true) . ' => ' . self::describe($item);
    208                     }
    209
+   210     1x              return '[' . implode(', ', $parts) . ']';
    211                 }
    212
+   213     2x          return is_object($value) ? 'object(' . $value::class . ')' : var_export($value, true);
    214             }
    215
+   216     2x      private static function times(int $count): string
    217             {
+   218     2x          return $count === 1 ? '1 time' : "{$count} times";
    219             }
    220
+   221     5x      private static function line(string $text): string
    222             {
+   223     5x          return addcslashes($text, "\0..\37\177");
    224             }
    225         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
