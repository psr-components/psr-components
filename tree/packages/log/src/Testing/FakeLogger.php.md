[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [log](../../README.md) / [src](../README.md) / [Testing](README.md) / `FakeLogger.php`

# `packages/log/src/Testing/FakeLogger.php`

**100.0%** of lines covered: 49 of 49.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/log/src/Testing/FakeLogger.php) at `ec97527`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Log\Testing;
      6
      7         use Closure;
      8         use Override;
      9         use Psr\Clock\ClockInterface;
     10         use Psr\Log\LoggerInterface;
     11         use PsrComponents\Clock\SystemClock;
     12         use PsrComponents\Log\Internal\Escaper;
     13         use PsrComponents\Log\Internal\Interpolator;
     14         use PsrComponents\Log\Internal\LevelMethods;
     15         use PsrComponents\Log\Internal\Normalizer;
     16         use PsrComponents\Log\LogLevel;
     17         use PsrComponents\Log\Testing\Internal\Assertions;
     18         use Stringable;
     19
     20         final class FakeLogger implements LoggerInterface
     21         {
     22             use LevelMethods;
     23
     24             /** @var list<Logged> */
     25             private array $logged = [];
     26
+    27   206x      public function __construct(private readonly ClockInterface $clock = new SystemClock()) {}
     28
     29             /** @param array<array-key, mixed> $context */
     30             #[Override]
+    31   205x      public function log(mixed $level, string|Stringable $message, array $context = []): void
     32             {
+    33   205x          $template = (string) $message;
+    34   205x          $this->logged[] = new Logged(LogLevel::parse($level), $template, $context, Interpolator::interpolate($template, $context), $this->clock->now());
     35             }
     36
     37             /** @return list<Logged> */
+    38    23x      public function logged(): array
     39             {
+    40    23x          return $this->logged;
     41             }
     42
+    43     1x      public function reset(): void
     44             {
+    45     1x          $this->logged = [];
     46             }
     47
     48             /** @param (Closure(Logged): bool)|string|null $match */
+    49     6x      public function assertLogged(LogLevel|string|null $level = null, Closure|string|null $match = null, ?int $times = null): void
     50             {
+    51     6x          if ($times !== null && $times < 0) {
+    52     2x              throw new InvalidExpectation('times', "The expected number of log records must be zero or greater; got {$times}.");
     53                 }
     54
+    55     5x          $level = $level === null ? null : LogLevel::parse($level);
+    56     4x          $found = $this->count($level, $match);
     57
+    58     3x          if ($times === null && $found === 0) {
+    59     2x              Assertions::fail('Expected ' . self::article(self::describe($level, $match, false)) . '. ' . $this->recorded());
     60                 }
     61
+    62     3x          if ($times !== null && $found !== $times) {
+    63     1x              Assertions::fail("Expected {$times} " . self::describe($level, $match, $times !== 1) . ", but found {$found}. " . $this->recorded());
     64                 }
     65
+    66     3x          Assertions::pass();
     67             }
     68
     69             /** @param (Closure(Logged): bool)|string|null $match */
+    70     3x      public function assertNotLogged(LogLevel|string|null $level = null, Closure|string|null $match = null): void
     71             {
+    72     3x          $level = $level === null ? null : LogLevel::parse($level);
+    73     2x          $found = $this->count($level, $match);
     74
+    75     1x          if ($found !== 0) {
+    76     1x              Assertions::fail('Expected no ' . self::describe($level, $match, true) . ", but found {$found}. " . $this->recorded());
     77                 }
     78
+    79     1x          Assertions::pass();
     80             }
     81
+    82     4x      public function assertNothingLogged(): void
     83             {
+    84     4x          if ($this->logged !== []) {
+    85     3x              Assertions::fail('Expected nothing to be logged. ' . $this->recorded());
     86                 }
     87
+    88     2x          Assertions::pass();
     89             }
     90
     91             /** @param (Closure(Logged): bool)|string|null $match */
+    92     5x      private function count(?LogLevel $level, Closure|string|null $match): int
     93             {
+    94     5x          $found = 0;
     95
+    96     5x          foreach ($this->logged as $record) {
+    97     5x              if ($level instanceof LogLevel && $record->level !== $level) {
+    98     3x                  continue;
     99                     }
    100
+   101     5x              if (is_string($match) ? $record->template === $match : (!$match instanceof Closure || self::matches($match, $record))) {
+   102     4x                  ++$found;
    103                     }
    104                 }
    105
+   106     4x          return $found;
    107             }
    108
    109             /** @param Closure(Logged): mixed $match */
+   110     4x      private static function matches(Closure $match, Logged $record): bool
    111             {
+   112     4x          $result = $match($record);
    113
+   114     4x          if (!is_bool($result)) {
+   115     1x              throw new InvalidExpectation('match', 'The match callback must return true or false; it returned ' . get_debug_type($result) . '.');
    116                 }
    117
+   118     3x          return $result;
    119             }
    120
+   121     5x      private function recorded(): string
    122             {
+   123     5x          if ($this->logged === []) {
+   124     1x              return 'Nothing was logged.';
    125                 }
    126
+   127     5x          $lines = array_map(static function (Logged $record): string {
+   128     5x              $line = sprintf('- %s "%s"', $record->level->value, Escaper::line($record->template));
    129
+   130     5x              if ($record->message !== $record->template) {
+   131     3x                  $line .= ' (' . Escaper::line($record->message) . ')';
    132                     }
    133
+   134     5x              if ($record->context !== []) {
+   135     4x                  $line .= ' ' . json_encode(Normalizer::context($record->context), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    136                     }
    137
+   138     5x              return $line;
+   139     5x          }, $this->logged);
    140
+   141     5x          return "Logged:\n" . implode("\n", $lines);
    142             }
    143
    144             /** @param (Closure(Logged): bool)|string|null $match */
+   145     3x      private static function describe(?LogLevel $level, Closure|string|null $match, bool $plural): string
    146             {
+   147     3x          $noun = ($level instanceof LogLevel ? $level->value . ' ' : '') . ($plural ? 'records' : 'record');
    148
    149                 return match (true) {
+   150     1x              $match === null => $noun,
+   151     3x              is_string($match) => "{$noun} matching \"{$match}\"",
+   152     3x              default => "{$noun} matching the given callback",
    153                 };
    154             }
    155
+   156     2x      private static function article(string $phrase): string
    157             {
+   158     2x          return (in_array($phrase[0], ['a', 'e', 'i', 'o', 'u'], true) ? 'an ' : 'a ') . $phrase;
    159             }
    160         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
