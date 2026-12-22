[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [clock](../../README.md) / [src](../README.md) / [Testing](README.md) / `FakeClock.php`

# `packages/clock/src/Testing/FakeClock.php`

**100.0%** of lines covered: 74 of 74.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/clock/src/Testing/FakeClock.php) at `ec97527`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Clock\Testing;
      6
      7         use Closure;
      8         use DateInterval;
      9         use DateMalformedStringException;
     10         use DateTimeImmutable;
     11         use DateTimeZone;
     12         use Override;
     13         use PsrComponents\Clock\Exceptions\InvalidDuration;
     14         use PsrComponents\Clock\Exceptions\InvalidTime;
     15         use PsrComponents\Clock\Internal\Duration;
     16         use PsrComponents\Clock\Internal\Timezone;
     17         use PsrComponents\Clock\Operation;
     18         use PsrComponents\Clock\Testing\Internal\Assertions;
     19         use PsrComponents\Clock\VirtualClock;
     20
     21         final class FakeClock implements VirtualClock
     22         {
     23             /**
     24              * @var list<float>
     25              */
     26             private array $slept = [];
     27
     28             public readonly DateTimeZone $timezone;
     29
     30             private DateTimeImmutable $now;
     31
+    32  1781x      public function __construct(DateTimeImmutable|string $now = 'now', DateTimeZone|string $timezone = 'UTC')
     33             {
+    34  1781x          $this->timezone = Timezone::from($timezone);
+    35  1780x          $this->now = $this->instant($now);
     36             }
     37
     38             #[Override]
+    39   719x      public function now(): DateTimeImmutable
     40             {
+    41   719x          return $this->now;
     42             }
     43
     44             #[Override]
+    45    80x      public function sleep(float|int $seconds): void
     46             {
+    47    80x          $microseconds = self::microseconds($seconds, Operation::Sleep);
+    48    69x          $this->move($microseconds);
+    49    69x          $this->slept[] = (float) $microseconds / 1_000_000.0;
     50             }
     51
+    52    79x      public function advance(float|int|DateInterval $by): void
     53             {
+    54    79x          if (!$by instanceof DateInterval) {
+    55    73x              $this->move(self::microseconds($by, Operation::Advance));
     56
+    57    70x              return;
     58                 }
     59
+    60     6x          $target = $this->now->add($by);
     61
+    62     6x          if ($target < $this->now) {
+    63     2x              throw new InvalidDuration(round((float) $target->format('U.u') - (float) $this->now->format('U.u'), 6), Operation::Advance);
     64                 }
     65
+    66     4x          $this->now = $target;
     67             }
     68
+    69     2x      public function set(DateTimeImmutable|string $to): void
     70             {
+    71     2x          $this->now = $this->instant($to);
     72             }
     73
     74             /**
     75              * @return list<float>
     76              */
+    77    13x      public function slept(): array
     78             {
+    79    13x          return $this->slept;
     80             }
     81
+    82     1x      public function reset(): void
     83             {
+    84     1x          $this->slept = [];
     85             }
     86
+    87    32x      public function assertSlept(float|int|Closure|null $match = null, ?int $times = null): void
     88             {
+    89    32x          if (null !== $times && $times < 0) {
+    90     1x              throw new InvalidExpectation('times', "The expected number of sleeps must be zero or greater; got {$times}.");
     91                 }
     92
+    93    31x          if (null === $match && null === $times) {
+    94     3x              if ([] === $this->slept) {
+    95     2x                  Assertions::fail('Expected the clock to sleep, but it never slept.');
     96                     }
     97
+    98     1x              Assertions::pass();
     99
+   100     1x              return;
    101                 }
    102
+   103    29x          $found = $this->count($match);
    104
+   105    26x          if (null === $times) {
+   106    17x              if (0 === $found) {
+   107     5x                  Assertions::fail('Expected a ' . self::describe($match) . '. ' . $this->recorded());
    108                     }
    109
+   110    12x              Assertions::pass();
    111
+   112    12x              return;
    113                 }
    114
+   115    10x          if ($found !== $times) {
+   116     4x              $what = 1 === $times ? self::describe($match) : 'sleeps' . substr(self::describe($match), strlen('sleep'));
+   117     4x              Assertions::fail("Expected {$times} {$what}, but found {$found}. " . $this->recorded());
    118                 }
    119
+   120     7x          Assertions::pass();
    121             }
    122
+   123     5x      public function assertNotSlept(float|int|Closure $match): void
    124             {
+   125     5x          $found = $this->count($match);
    126
+   127     3x          if (0 !== $found) {
+   128     2x              Assertions::fail('Expected no ' . self::describe($match) . ", but found {$found}. " . $this->recorded());
    129                 }
    130
+   131     1x          Assertions::pass();
    132             }
    133
+   134    11x      public function assertNothingSlept(): void
    135             {
+   136    11x          if ([] !== $this->slept) {
+   137     1x              Assertions::fail('Expected the clock never to sleep. ' . $this->recorded());
    138                 }
    139
+   140    10x          Assertions::pass();
    141             }
    142
+   143  1780x      private function instant(DateTimeImmutable|string $time): DateTimeImmutable
    144             {
+   145  1780x          if ($time instanceof DateTimeImmutable) {
+   146     2x              return $time->setTimezone($this->timezone);
    147                 }
    148
+   149  1779x          if ('' === trim($time)) {
+   150     1x              throw new InvalidTime($time);
    151                 }
    152
    153                 try {
+   154  1779x              return new DateTimeImmutable($time, $this->timezone)->setTimezone($this->timezone);
+   155     2x          } catch (DateMalformedStringException $exception) {
+   156     2x              throw new InvalidTime($time, $exception);
    157                 }
    158             }
    159
+   160   139x      private function move(int $microseconds): void
    161             {
+   162   139x          $micro = $this->now->getMicrosecond() + $microseconds % 1_000_000;
+   163   139x          $this->now = DateTimeImmutable::createFromTimestamp($this->now->getTimestamp() + intdiv($microseconds, 1_000_000) + intdiv($micro, 1_000_000))
+   164   139x              ->setMicrosecond($micro % 1_000_000)
+   165   139x              ->setTimezone($this->timezone);
    166             }
    167
+   168    32x      private function count(float|int|Closure|null $match): int
    169             {
+   170    32x          if (null === $match) {
+   171     4x              return count($this->slept);
    172                 }
    173
+   174    29x          $found = 0;
    175
+   176    29x          foreach ($this->slept as $seconds) {
+   177    28x              $matches = $match instanceof Closure
+   178    14x                  ? self::matches($match, $seconds)
+   179    15x                  : self::microseconds($match, Operation::Expect) === self::microseconds($seconds, Operation::Sleep);
    180
+   181    24x              if ($matches) {
+   182    20x                  ++$found;
    183                     }
    184                 }
    185
+   186    25x          return $found;
    187             }
    188
+   189    14x      private static function matches(Closure $match, float $seconds): bool
    190             {
+   191    14x          $result = $match($seconds);
    192
+   193    14x          if (!is_bool($result)) {
+   194     3x              throw new InvalidExpectation('match', 'The match callback must return true or false; it returned ' . get_debug_type($result) . '.');
    195                 }
    196
+   197    11x          return $result;
    198             }
    199
+   200    12x      private function recorded(): string
    201             {
+   202    12x          $sleeps = [] === $this->slept ? 'none' : implode(', ', array_map(self::seconds(...), $this->slept));
    203
+   204    12x          return "Recorded sleeps: {$sleeps}.";
    205             }
    206
+   207    11x      private static function describe(float|int|Closure|null $match): string
    208             {
    209                 return match (true) {
+   210    11x              null === $match => 'sleep',
+   211     9x              $match instanceof Closure => 'sleep matching the given callback',
+   212    11x              default => sprintf('sleep of %s %s', self::seconds($match), 1.0 === (float) $match ? 'second' : 'seconds'),
    213                 };
    214             }
    215
+   216    12x      private static function seconds(float|int $seconds): string
    217             {
+   218    12x          return rtrim(rtrim(sprintf('%.6F', $seconds), '0'), '.');
    219             }
    220
+   221   153x      private static function microseconds(float|int $seconds, Operation $operation): int
    222             {
+   223   153x          if ($seconds >= 0 && $seconds <= InvalidDuration::MAXIMUM_SECONDS) {
+   224   139x              return is_int($seconds) ? $seconds * 1_000_000 : (int) round($seconds * 1_000_000.0);
    225                 }
    226
+   227    15x          return (int) Duration::seconds($seconds, $operation);
    228             }
    229         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
