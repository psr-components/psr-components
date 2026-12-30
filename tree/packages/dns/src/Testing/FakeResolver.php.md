[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Testing](README.md) / `FakeResolver.php`

# `packages/dns/src/Testing/FakeResolver.php`

**100.0%** of lines covered: 84 of 84.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/dns/src/Testing/FakeResolver.php) at `ffb040d`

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
      5         namespace PsrComponents\Dns\Testing;
      6
      7         use Override;
      8         use PsrComponents\Dns\Exceptions\InvalidName;
      9         use PsrComponents\Dns\Exceptions\InvalidOption;
     10         use PsrComponents\Dns\Exceptions\NameNotFound;
     11         use PsrComponents\Dns\Internal\Config;
     12         use PsrComponents\Dns\Internal\Names;
     13         use PsrComponents\Dns\Internal\Text;
     14         use PsrComponents\Dns\RecordInterface;
     15         use PsrComponents\Dns\ResolverInterface;
     16         use PsrComponents\Dns\Testing\Internal\Assertions;
     17         use PsrComponents\Dns\Type;
     18         use Throwable;
     19
     20         final class FakeResolver implements ResolverInterface
     21         {
     22             /** @var array<string, non-empty-list<string>> */
     23             private array $addresses = [];
     24
     25             /** @var array<string, list<RecordInterface>> */
     26             private array $records = [];
     27
     28             /** @var array<string, Throwable> */
     29             private array $failures = [];
     30
     31             /** @var list<string> */
     32             private array $resolved = [];
     33
     34             /** @var list<array{string, int}> */
     35             private array $queried = [];
     36
     37             /**
     38              * @param array<mixed> $addresses
     39              * @throws InvalidExpectation
     40              */
+    41    26x      public function returns(string $name, array $addresses): void
     42             {
+    43    26x          $key = self::expected($name);
+    44    25x          $canonical = [];
     45
+    46    25x          foreach ($addresses as $address) {
+    47    24x              if (! is_string($address)) {
+    48     1x                  throw new InvalidExpectation('addresses', 'Every address must be an IP address in text; got ' . get_debug_type($address) . '.');
     49                     }
     50
+    51    23x              $checked = Config::canonical($address);
     52
+    53    23x              if ($checked === null) {
+    54     2x                  throw new InvalidExpectation('addresses', 'Every address must be an IP address in text; got "' . self::line($address) . '".');
     55                     }
     56
+    57    21x              $canonical[] = $checked;
     58                 }
     59
+    60    22x          if ($canonical === []) {
+    61     1x              throw new InvalidExpectation('addresses', 'Give at least one address; to make the name fail, use fails().');
     62                 }
     63
+    64    21x          unset($this->failures[$key]);
+    65    21x          $this->addresses[$key] = $canonical;
     66             }
     67
     68             /**
     69              * @param array<mixed> $records
     70              * @throws InvalidExpectation
     71              */
+    72    24x      public function records(string $name, Type|int $type, array $records): void
     73             {
+    74    24x          $key = self::expected($name);
+    75    23x          $number = self::number($type);
     76
+    77    20x          $listed = [];
     78
+    79    20x          foreach ($records as $record) {
+    80    19x              if (!$record instanceof RecordInterface) {
+    81     1x                  throw new InvalidExpectation('records', 'Every record must implement RecordInterface; got ' . get_debug_type($record) . '.');
     82                     }
     83
+    84    18x              if ($record->type !== $number) {
+    85     1x                  throw new InvalidExpectation('records', "Every record must have type {$number}; got a record of type {$record->type}.");
     86                     }
     87
+    88    17x              $listed[] = $record;
     89                 }
     90
+    91    18x          unset($this->failures[$key]);
+    92    18x          $this->records[$key . "\0" . $number] = $listed;
     93             }
     94
     95             /**
     96              * @throws InvalidExpectation
     97              */
+    98    15x      public function fails(string $name, Throwable $with): void
     99             {
+   100    15x          $key = self::expected($name);
    101
+   102    14x          $this->failures[$key] = $with;
+   103    14x          unset($this->addresses[$key]);
    104
+   105    14x          foreach (array_keys($this->records) as $stored) {
+   106    13x              if (str_starts_with($stored, $key . "\0")) {
+   107     2x                  unset($this->records[$stored]);
    108                     }
    109                 }
    110             }
    111
    112             /** @return non-empty-list<string> */
    113             #[Override]
+   114    16x      public function resolve(string $name): array
    115             {
+   116    16x          $literal = Config::canonical($name);
+   117    16x          $key = $literal === null ? self::key($name) : '';
+   118    15x          $this->resolved[] = $name;
    119
+   120    15x          if ($literal !== null) {
+   121     1x              return [$literal];
    122                 }
    123
+   124    14x          if (isset($this->failures[$key])) {
+   125     2x              throw $this->failures[$key];
    126                 }
    127
+   128    12x          return $this->addresses[$key] ?? throw new NameNotFound(Names::ascii($name));
    129             }
    130
    131             /** @return list<RecordInterface> */
    132             #[Override]
+   133    17x      public function query(string $name, Type|int $type): array
    134             {
+   135    17x          $number = $type instanceof Type ? $type->value : $type;
    136
+   137    17x          if ($number < 0 || $number > 65_535) {
+   138     2x              throw new InvalidOption('type', \sprintf('is %d, outside 0 to 65,535', $number));
    139                 }
    140
+   141    15x          $key = self::key($name);
+   142    14x          $this->queried[] = [$name, $number];
    143
+   144    14x          if (isset($this->failures[$key])) {
+   145     2x              throw $this->failures[$key];
    146                 }
    147
+   148    12x          return $this->records[$key . "\0" . $number] ?? [];
    149             }
    150
    151             /** @return list<string> */
+   152     2x      public function resolved(): array
    153             {
+   154     2x          return $this->resolved;
    155             }
    156
    157             /** @return list<array{string, int}> */
+   158     2x      public function queried(): array
    159             {
+   160     2x          return $this->queried;
    161             }
    162
+   163     1x      public function reset(): void
    164             {
+   165     1x          $this->resolved = [];
+   166     1x          $this->queried = [];
    167             }
    168
    169             /**
    170              * @throws InvalidExpectation
    171              */
+   172     3x      public function assertResolved(string $name): void
    173             {
+   174     3x          $key = self::expected($name);
    175
+   176     1x          foreach ($this->resolved as $asked) {
+   177     1x              if (self::same($asked, $key)) {
+   178     1x                  Assertions::pass();
    179
+   180     1x                  return;
    181                     }
    182                 }
    183
+   184     1x          Assertions::fail('Expected resolve() to be called for "' . self::line($name) . '". ' . $this->recorded());
    185             }
    186
    187             /**
    188              * @throws InvalidExpectation
    189              */
+   190     5x      public function assertQueried(string $name, Type|int $type): void
    191             {
+   192     5x          $key = self::expected($name);
+   193     4x          $number = self::number($type);
    194
+   195     1x          foreach ($this->queried as [$asked, $kind]) {
+   196     1x              if ($kind === $number && self::same($asked, $key)) {
+   197     1x                  Assertions::pass();
    198
+   199     1x                  return;
    200                     }
    201                 }
    202
+   203     1x          Assertions::fail('Expected query() to be called for "' . self::line($name) . '" with ' . self::describe($number) . '. ' . $this->recorded());
    204             }
    205
+   206     2x      public function assertNothingAsked(): void
    207             {
+   208     2x          if ($this->resolved !== [] || $this->queried !== []) {
+   209     1x              Assertions::fail('Expected nothing to be asked of the resolver. ' . $this->recorded());
    210                 }
    211
+   212     2x          Assertions::pass();
    213             }
    214
+   215     3x      private function recorded(): string
    216             {
+   217     3x          if ($this->resolved === [] && $this->queried === []) {
+   218     1x              return 'Nothing was asked.';
    219                 }
    220
+   221     3x          $asked = array_map(static fn(string $name): string => 'resolve "' . self::line($name) . '"', $this->resolved);
    222
+   223     3x          foreach ($this->queried as [$name, $type]) {
+   224     1x              $asked[] = 'query "' . self::line($name) . '" ' . self::describe($type);
    225                 }
    226
+   227     3x          return 'Asked: ' . implode('; ', $asked) . '.';
    228             }
    229
+   230     2x      private static function same(string $asked, string $key): bool
    231             {
+   232     2x          return self::key($asked) === $key;
    233             }
    234
+   235    41x      private static function key(string $name): string
    236             {
+   237    41x          return strtolower(Names::ascii($name));
    238             }
    239
+   240    39x      private static function expected(string $name): string
    241             {
    242                 try {
+   243    39x              return self::key($name);
+   244     6x          } catch (InvalidName $invalid) {
+   245     6x              throw new InvalidExpectation('name', $invalid->getMessage());
    246                 }
    247             }
    248
+   249    25x      private static function number(Type|int $type): int
    250             {
+   251    25x          $number = $type instanceof Type ? $type->value : $type;
    252
+   253    25x          if ($number < 0 || $number > 65_535) {
+   254     4x              throw new InvalidExpectation('type', "A record type is from 0 to 65535; got {$number}.");
    255                 }
    256
+   257    21x          return $number;
    258             }
    259
+   260     1x      private static function describe(int $type): string
    261             {
+   262     1x          $named = Type::tryFrom($type);
    263
+   264     1x          return $named === null ? "type {$type}" : "type {$type} ({$named->name})";
    265             }
    266
+   267     5x      private static function line(string $text): string
    268             {
+   269     5x          return Text::shown($text);
    270             }
    271         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
