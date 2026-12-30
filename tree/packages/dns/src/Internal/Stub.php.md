[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Stub.php`

# `packages/dns/src/Internal/Stub.php`

**100.0%** of lines covered: 66 of 66.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/dns/src/Internal/Stub.php) at `ffb040d`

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
      8         use Override;
      9         use PsrComponents\Async\Scope;
     10         use PsrComponents\Dns\Exceptions\InvalidOption;
     11         use PsrComponents\Dns\Record\A;
     12         use PsrComponents\Dns\Record\Aaaa;
     13         use PsrComponents\Dns\Record\Ptr;
     14         use PsrComponents\Dns\Source;
     15         use Throwable;
     16
     17         /** @internal */
     18         final readonly class Stub implements Backend
     19         {
     20             /**
     21              * @param Closure(): Config $config
     22              * @param (Closure(): Hosts)|null $hosts
     23              */
+    24   217x      public function __construct(private Closure $config, private ?Closure $hosts, private Questions $questions, private Reports $reports) {}
     25
     26             #[Override]
+    27    95x      public function addresses(string $name, Trace $trace): array
     28             {
+    29    95x          $absolute = $name !== '.' && str_ends_with($name, '.');
+    30    95x          $bare = $absolute ? substr($name, 0, -1) : $name;
     31
+    32    95x          if (self::under($bare, 'localhost')) {
+    33    14x              return [new Outcome($bare, 1, null, records: [A::of($bare, '127.0.0.1', 0)], exists: true), new Outcome($bare, 28, null, records: [Aaaa::of($bare, '::1', 0)], exists: true)];
     34                 }
     35
+    36    81x          if (self::under($bare, 'invalid')) {
+    37     8x              return [new Outcome($bare, 1, null, exists: false), new Outcome($bare, 28, null, exists: false)];
     38                 }
     39
+    40    73x          $listed = $this->listed($bare);
     41
+    42    73x          if ($listed !== null) {
+    43     8x              return $listed;
     44                 }
     45
+    46    67x          $candidates = $absolute || $name === '.' ? [$bare] : self::candidates($bare, ($this->config)());
+    47    67x          $last = array_pop($candidates);
     48
+    49    67x          foreach ($candidates as $candidate) {
+    50    24x              $outcomes = $this->both($candidate, $trace);
     51
+    52    24x              if (self::decided($outcomes[0]) || self::decided($outcomes[1])) {
+    53    12x                  return $outcomes;
     54                     }
     55                 }
     56
+    57    55x          return $this->both($last, $trace);
     58             }
     59
     60             #[Override]
+    61    78x      public function records(string $name, int $type, Trace $trace): Outcome
     62             {
+    63    78x          if (self::under($name, 'localhost')) {
+    64    14x              return new Outcome($name, $type, null, records: match ($type) {
+    65    12x                  1 => [A::of($name, '127.0.0.1', 0)],
+    66    10x                  28 => [Aaaa::of($name, '::1', 0)],
+    67    14x                  default => [],
+    68    14x              }, exists: true);
     69                 }
     70
+    71    64x          if (self::under($name, 'invalid')) {
+    72     8x              return new Outcome($name, $type, null, exists: false);
     73                 }
     74
+    75    56x          return $this->questions->ask($name, $type, $trace);
     76             }
     77
     78             #[Override]
+    79    28x      public function names(string $address, Trace $trace): Outcome
     80             {
+    81    28x          $arpa = Arpa::name($address);
+    82    28x          $records = [];
     83
+    84    28x          foreach ($this->hosts instanceof Closure ? ($this->hosts)()->names($address) : [] as $host) {
     85                     try {
+    86     6x                  $records[] = Ptr::of($arpa, $host, 0);
+    87     4x              } catch (InvalidOption) {
     88                     }
     89                 }
     90
+    91    28x          if ($records === []) {
+    92    24x              return $this->questions->ask($arpa, 12, $trace);
     93                 }
     94
+    95     4x          $outcome = new Outcome($arpa, 12, Source::Hosts, records: $records, exists: true);
+    96     4x          $this->reports->question($outcome);
     97
+    98     4x          return $outcome;
     99             }
    100
    101             #[Override]
+   102    13x      public function close(): void
    103             {
+   104    13x          $this->questions->close();
    105             }
    106
    107             /** @return array{Outcome, Outcome}|null */
+   108    73x      private function listed(string $name): ?array
    109             {
+   110    73x          $addresses = $this->hosts instanceof Closure ? ($this->hosts)()->addresses($name) : [];
    111
+   112    73x          if ($addresses === []) {
+   113    67x              return null;
    114                 }
    115
+   116     8x          $four = [];
+   117     8x          $six = [];
    118
+   119     8x          foreach ($addresses as $address) {
+   120     8x              $packed = (string) Config::packed($address);
+   121     8x              $text = (string) Config::canonical($address);
    122
+   123     8x              if (\strlen($packed) === 4) {
+   124     8x                  $four[] = new A($name, 1, 0, $packed, $text);
    125                     } else {
+   126     6x                  $six[] = new Aaaa($name, 28, 0, substr($packed, 0, 16), $text);
    127                     }
    128                 }
    129
+   130     8x          $outcomes = [new Outcome($name, 1, Source::Hosts, records: $four, exists: true), new Outcome($name, 28, Source::Hosts, records: $six, exists: true)];
+   131     8x          $this->reports->question($outcomes[0]);
+   132     8x          $this->reports->question($outcomes[1]);
    133
+   134     8x          return $outcomes;
    135             }
    136
    137             /** @return array{Outcome, Outcome} */
+   138    67x      private function both(string $name, Trace $trace): array
    139             {
+   140    67x          $outcomes = Scope::all([
+   141    67x              fn(): Outcome => $this->questions->ask($name, 1, $trace),
+   142    67x              fn(): Outcome => $this->questions->ask($name, 28, $trace),
+   143    67x          ]);
    144
+   145    57x          return [$outcomes[0], $outcomes[1]];
    146             }
    147
    148             /** @return non-empty-list<string> */
+   149    63x      private static function candidates(string $name, Config $config): array
    150             {
+   151    63x          $suffixed = [];
    152
+   153    63x          foreach ($config->search as $suffix) {
+   154    24x              $candidate = $name . '.' . $suffix;
    155
+   156    24x              if (\strlen($candidate) <= 253) {
+   157    24x                  $suffixed[] = $candidate;
    158                     }
    159                 }
    160
+   161    63x          return substr_count($name, '.') >= $config->ndots ? [$name, ...$suffixed] : [...$suffixed, $name];
    162             }
    163
+   164    24x      private static function decided(Outcome $outcome): bool
    165             {
+   166    24x          return $outcome->records !== [] || $outcome->failure instanceof Throwable;
    167             }
    168
+   169   144x      private static function under(string $name, string $zone): bool
    170             {
+   171   144x          $lower = strtolower($name);
    172
+   173   144x          return $lower === $zone || str_ends_with($lower, '.' . $zone);
    174             }
    175         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
