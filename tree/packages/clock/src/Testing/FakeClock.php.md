[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [clock](../../README.md) / [src](../README.md) / [Testing](README.md) / `FakeClock.php`

# `packages/clock/src/Testing/FakeClock.php`

**100.0%** of lines covered: 75 of 75.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2b67f7238d857c50d45619720f824a7cd25b920b/packages/clock/src/Testing/FakeClock.php) at `2b67f72`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-26 | no change | 100.0% | [#102 feat\(async\): add the core runtime](https://github.com/psr-components/psr-components/pull/102) |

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
+    32  2050x      public function __construct(DateTimeImmutable|string $now = 'now', DateTimeZone|string $timezone = 'UTC')
     33             {
+    34  2050x          $this->timezone = Timezone::from($timezone);
+    35  2049x          $this->now = $this->instant($now);
     36             }
     37
     38             #[Override]
+    39   971x      public function now(): DateTimeImmutable
     40             {
+    41   971x          return $this->now;
     42             }
     43
     44             #[Override]
+    45    81x      public function sleep(float|int $seconds): void
     46             {
+    47    81x          $microseconds = self::microseconds($seconds, Operation::Sleep);
+    48    70x          $this->move($microseconds);
+    49    70x          $this->slept[] = (float) $microseconds / 1_000_000.0;
     50             }
     51
     52             #[Override]
+    53   182x      public function advance(float|int|DateInterval $by): void
     54             {
+    55   182x          if (!$by instanceof DateInterval) {
+    56   176x              $this->move(self::microseconds($by, Operation::Advance));
     57
+    58   173x              return;
     59                 }
     60
+    61     6x          $target = $this->now->add($by);
     62
+    63     6x          if ($target < $this->now) {
+    64     2x              throw new InvalidDuration(round((float) $target->format('U.u') - (float) $this->now->format('U.u'), 6), Operation::Advance);
     65                 }
     66
+    67     4x          $this->now = $target;
     68             }
     69
     70             #[Override]
+    71   108x      public function record(float|int $seconds): void
     72             {
+    73   108x          $this->slept[] = (float) self::microseconds($seconds, Operation::Sleep) / 1_000_000.0;
     74             }
     75
+    76     2x      public function set(DateTimeImmutable|string $to): void
     77             {
+    78     2x          $this->now = $this->instant($to);
     79             }
     80
     81             /**
     82              * @return list<float>
     83              */
+    84    24x      public function slept(): array
     85             {
+    86    24x          return $this->slept;
     87             }
     88
+    89     1x      public function reset(): void
     90             {
+    91     1x          $this->slept = [];
     92             }
     93
+    94    34x      public function assertSlept(float|int|Closure|null $match = null, ?int $times = null): void
     95             {
+    96    34x          if (null !== $times && $times < 0) {
+    97     1x              throw new InvalidExpectation('times', "The expected number of sleeps must be zero or greater; got {$times}.");
     98                 }
     99
+   100    33x          if (null === $match && null === $times) {
+   101     3x              if ([] === $this->slept) {
+   102     2x                  Assertions::fail('Expected the clock to sleep, but it never slept.');
    103                     }
    104
+   105     1x              Assertions::pass();
    106
+   107     1x              return;
    108                 }
    109
+   110    31x          $found = $this->count($match);
    111
+   112    28x          if (null === $times) {
+   113    17x              if (0 === $found) {
+   114     5x                  Assertions::fail('Expected a ' . self::describe($match) . '. ' . $this->recorded());
    115                     }
    116
+   117    12x              Assertions::pass();
    118
+   119    12x              return;
    120                 }
    121
+   122    12x          if ($found !== $times) {
+   123     4x              $what = 1 === $times ? self::describe($match) : 'sleeps' . substr(self::describe($match), strlen('sleep'));
+   124     4x              Assertions::fail("Expected {$times} {$what}, but found {$found}. " . $this->recorded());
    125                 }
    126
+   127     9x          Assertions::pass();
    128             }
    129
+   130     5x      public function assertNotSlept(float|int|Closure $match): void
    131             {
+   132     5x          $found = $this->count($match);
    133
+   134     3x          if (0 !== $found) {
+   135     2x              Assertions::fail('Expected no ' . self::describe($match) . ", but found {$found}. " . $this->recorded());
    136                 }
    137
+   138     1x          Assertions::pass();
    139             }
    140
+   141    11x      public function assertNothingSlept(): void
    142             {
+   143    11x          if ([] !== $this->slept) {
+   144     1x              Assertions::fail('Expected the clock never to sleep. ' . $this->recorded());
    145                 }
    146
+   147    10x          Assertions::pass();
    148             }
    149
+   150  2049x      private function instant(DateTimeImmutable|string $time): DateTimeImmutable
    151             {
+   152  2049x          if ($time instanceof DateTimeImmutable) {
+   153     2x              return $time->setTimezone($this->timezone);
    154                 }
    155
+   156  2048x          if ('' === trim($time)) {
+   157     1x              throw new InvalidTime($time);
    158                 }
    159
    160                 try {
+   161  2048x              return new DateTimeImmutable($time, $this->timezone)->setTimezone($this->timezone);
+   162     2x          } catch (DateMalformedStringException $exception) {
+   163     2x              throw new InvalidTime($time, $exception);
    164                 }
    165             }
    166
+   167   243x      private function move(int $microseconds): void
    168             {
+   169   243x          $micro = $this->now->getMicrosecond() + $microseconds % 1_000_000;
+   170   243x          $this->now = DateTimeImmutable::createFromTimestamp($this->now->getTimestamp() + intdiv($microseconds, 1_000_000) + intdiv($micro, 1_000_000))
+   171   243x              ->setMicrosecond($micro % 1_000_000)
+   172   243x              ->setTimezone($this->timezone);
    173             }
    174
+   175    34x      private function count(float|int|Closure|null $match): int
    176             {
+   177    34x          if (null === $match) {
+   178     4x              return count($this->slept);
    179                 }
    180
+   181    31x          $found = 0;
    182
+   183    31x          foreach ($this->slept as $seconds) {
+   184    30x              $matches = $match instanceof Closure
+   185    14x                  ? self::matches($match, $seconds)
+   186    17x                  : self::microseconds($match, Operation::Expect) === self::microseconds($seconds, Operation::Sleep);
    187
+   188    26x              if ($matches) {
+   189    22x                  ++$found;
    190                     }
    191                 }
    192
+   193    27x          return $found;
    194             }
    195
+   196    14x      private static function matches(Closure $match, float $seconds): bool
    197             {
+   198    14x          $result = $match($seconds);
    199
+   200    14x          if (!is_bool($result)) {
+   201     3x              throw new InvalidExpectation('match', 'The match callback must return true or false; it returned ' . get_debug_type($result) . '.');
    202                 }
    203
+   204    11x          return $result;
    205             }
    206
+   207    12x      private function recorded(): string
    208             {
+   209    12x          $sleeps = [] === $this->slept ? 'none' : implode(', ', array_map(self::seconds(...), $this->slept));
    210
+   211    12x          return "Recorded sleeps: {$sleeps}.";
    212             }
    213
+   214    11x      private static function describe(float|int|Closure|null $match): string
    215             {
    216                 return match (true) {
+   217    11x              null === $match => 'sleep',
+   218     9x              $match instanceof Closure => 'sleep matching the given callback',
+   219    11x              default => sprintf('sleep of %s %s', self::seconds($match), 1.0 === (float) $match ? 'second' : 'seconds'),
    220                 };
    221             }
    222
+   223    12x      private static function seconds(float|int $seconds): string
    224             {
+   225    12x          return rtrim(rtrim(sprintf('%.6F', $seconds), '0'), '.');
    226             }
    227
+   228   289x      private static function microseconds(float|int $seconds, Operation $operation): int
    229             {
+   230   289x          if ($seconds >= 0 && $seconds <= InvalidDuration::MAXIMUM_SECONDS) {
+   231   274x              return is_int($seconds) ? $seconds * 1_000_000 : (int) round($seconds * 1_000_000.0);
    232                 }
    233
+   234    16x          return (int) Duration::seconds($seconds, $operation);
    235             }
    236         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
