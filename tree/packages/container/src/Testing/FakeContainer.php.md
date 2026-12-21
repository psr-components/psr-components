[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [container](../../README.md) / [src](../README.md) / [Testing](README.md) / `FakeContainer.php`

# `packages/container/src/Testing/FakeContainer.php`

**100.0%** of lines covered: 33 of 33.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/container/src/Testing/FakeContainer.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Container\Testing;
      6
      7         use Override;
      8         use Psr\Container\ContainerInterface;
      9         use PsrComponents\Container\Exceptions\NotFound;
     10         use PsrComponents\Container\Testing\Internal\Assertions;
     11
     12         final class FakeContainer implements ContainerInterface
     13         {
     14             /** @var list<string> */
     15             private array $resolved = [];
     16
     17             /**
     18              * @param array<string, mixed> $entries
     19              */
+    20    13x      public function __construct(private readonly array $entries = []) {}
     21
     22             /**
     23              * @throws NotFound
     24              */
     25             #[Override]
+    26     9x      public function get(string $id): mixed
     27             {
+    28     9x          $this->resolved[] = $id;
     29
+    30     9x          if (!\array_key_exists($id, $this->entries)) {
+    31     3x              throw new NotFound($id, \sprintf("is not one of the fake's entries. Pass it to new FakeContainer([%s => ...])", self::literal($id)));
     32                 }
     33
+    34     7x          return $this->entries[$id];
     35             }
     36
     37             #[Override]
+    38     2x      public function has(string $id): bool
     39             {
+    40     2x          return \array_key_exists($id, $this->entries);
     41             }
     42
     43             /**
     44              * @return list<string>
     45              */
+    46     2x      public function resolved(): array
     47             {
+    48     2x          return $this->resolved;
     49             }
     50
+    51     1x      public function reset(): void
     52             {
+    53     1x          $this->resolved = [];
     54             }
     55
     56             /**
     57              * @throws InvalidExpectation
     58              */
+    59     6x      public function assertResolved(string $id, ?int $times = null): void
     60             {
+    61     6x          if ($times !== null && $times < 0) {
+    62     1x              throw new InvalidExpectation('times', "The expected number of times must be zero or greater; got {$times}.");
     63                 }
     64
+    65     5x          $found = \count(array_keys($this->resolved, $id, true));
+    66     5x          $described = '"' . self::line($id) . '" to be resolved';
     67
+    68     5x          if ($times === null && $found === 0) {
+    69     2x              Assertions::fail("Expected {$described}. " . $this->recorded());
     70                 }
     71
+    72     3x          if ($times !== null && $found !== $times) {
+    73     1x              Assertions::fail("Expected {$described} " . self::times($times) . ', but it was resolved ' . self::times($found) . '. ' . $this->recorded());
     74                 }
     75
+    76     2x          Assertions::pass();
     77             }
     78
+    79     3x      public function assertNotResolved(string $id): void
     80             {
+    81     3x          $found = \count(array_keys($this->resolved, $id, true));
     82
+    83     3x          if ($found !== 0) {
+    84     1x              Assertions::fail('Expected "' . self::line($id) . '" not to be resolved, but it was resolved ' . self::times($found) . '. ' . $this->recorded());
     85                 }
     86
+    87     2x          Assertions::pass();
     88             }
     89
+    90     3x      public function assertNothingResolved(): void
     91             {
+    92     3x          if ($this->resolved !== []) {
+    93     1x              Assertions::fail('Expected nothing to be resolved. ' . $this->recorded());
     94                 }
     95
+    96     2x          Assertions::pass();
     97             }
     98
+    99     5x      private function recorded(): string
    100             {
+   101     5x          return $this->resolved === [] ? 'Nothing was resolved.' : 'Resolved: ' . self::line(implode(', ', $this->resolved)) . '.';
    102             }
    103
+   104     2x      private static function times(int $count): string
    105             {
+   106     2x          return $count === 1 ? '1 time' : "{$count} times";
    107             }
    108
+   109     3x      private static function literal(string $id): string
    110             {
+   111     3x          if (preg_match('/[\x00-\x1F\x7F]/', $id) !== 1) {
+   112     2x              return var_export($id, true);
    113                 }
    114
+   115     1x          $escapes = ['"' => '\\"', '\\' => '\\\\', '$' => '\\$', "\x7F" => '\\x7F'];
    116
+   117     1x          foreach (range(0, 0x1F) as $code) {
+   118     1x              $escapes[\chr($code)] = \sprintf('\\x%02X', $code);
    119                 }
    120
+   121     1x          return '"' . strtr($id, $escapes) . '"';
    122             }
    123
+   124     7x      private static function line(string $text): string
    125             {
+   126     7x          return addcslashes($text, "\0..\37\177");
    127             }
    128         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
