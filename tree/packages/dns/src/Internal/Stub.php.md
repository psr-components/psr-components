[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Stub.php`

# `packages/dns/src/Internal/Stub.php`

**100.0%** of lines covered: 68 of 68.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/dns/src/Internal/Stub.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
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
      9         use PsrComponents\Dns\Exceptions\InvalidOption;
     10         use PsrComponents\Dns\Record\A;
     11         use PsrComponents\Dns\Record\Aaaa;
     12         use PsrComponents\Dns\Record\Ptr;
     13         use PsrComponents\Dns\Source;
     14         use Throwable;
     15
     16         /** @internal */
     17         final readonly class Stub implements Backend
     18         {
     19             /**
     20              * @param Closure(): Config $config
     21              * @param (Closure(): Hosts)|null $hosts
     22              */
+    23   238x      public function __construct(private Closure $config, private ?Closure $hosts, private Questions $questions, private Reports $reports) {}
     24
     25             #[Override]
+    26   116x      public function addresses(string $name, Trace $trace): array
     27             {
+    28   116x          $absolute = $name !== '.' && str_ends_with($name, '.');
+    29   116x          $bare = $absolute ? substr($name, 0, -1) : $name;
     30
+    31   116x          if (self::under($bare, 'localhost')) {
+    32    14x              return [new Outcome($bare, 1, null, records: [A::of($bare, '127.0.0.1', 0)], exists: true), new Outcome($bare, 28, null, records: [Aaaa::of($bare, '::1', 0)], exists: true)];
     33                 }
     34
+    35   102x          if (self::under($bare, 'invalid')) {
+    36     8x              return [new Outcome($bare, 1, null, exists: false), new Outcome($bare, 28, null, exists: false)];
     37                 }
     38
+    39    94x          $listed = $this->listed($bare);
     40
+    41    94x          if ($listed !== null) {
+    42     8x              return $listed;
     43                 }
     44
+    45    88x          $candidates = $absolute || $name === '.' ? [$bare] : self::candidates($bare, ($this->config)());
+    46    88x          $last = array_pop($candidates);
     47
+    48    88x          foreach ($candidates as $candidate) {
+    49    24x              $outcomes = $this->both($candidate, $trace);
     50
+    51    24x              if (self::decided($outcomes[0]) || self::decided($outcomes[1])) {
+    52    12x                  return $outcomes;
     53                     }
     54                 }
     55
+    56    76x          return $this->both($last, $trace);
     57             }
     58
     59             #[Override]
+    60    82x      public function records(string $name, int $type, Trace $trace): Outcome
     61             {
+    62    82x          if (self::under($name, 'localhost')) {
+    63    14x              return new Outcome($name, $type, null, records: match ($type) {
+    64    12x                  1 => [A::of($name, '127.0.0.1', 0)],
+    65    10x                  28 => [Aaaa::of($name, '::1', 0)],
+    66    14x                  default => [],
+    67    14x              }, exists: true);
     68                 }
     69
+    70    68x          if (self::under($name, 'invalid')) {
+    71     8x              return new Outcome($name, $type, null, exists: false);
     72                 }
     73
+    74    60x          return $this->questions->ask($name, $type, $trace);
     75             }
     76
     77             #[Override]
+    78    28x      public function names(string $address, Trace $trace): Outcome
     79             {
+    80    28x          $arpa = Arpa::name($address);
+    81    28x          $records = [];
     82
+    83    28x          foreach ($this->hosts instanceof Closure ? ($this->hosts)()->names($address) : [] as $host) {
     84                     try {
+    85     6x                  $records[] = Ptr::of($arpa, $host, 0);
+    86     4x              } catch (InvalidOption) {
     87                     }
     88                 }
     89
+    90    28x          if ($records === []) {
+    91    24x              return $this->questions->ask($arpa, 12, $trace);
     92                 }
     93
+    94     4x          $outcome = new Outcome($arpa, 12, Source::Hosts, records: $records, exists: true);
+    95     4x          $this->reports->question($outcome);
     96
+    97     4x          return $outcome;
     98             }
     99
    100             #[Override]
+   101    13x      public function close(): void
    102             {
+   103    13x          $this->questions->close();
    104             }
    105
    106             /** @return array{Outcome, Outcome}|null */
+   107    94x      private function listed(string $name): ?array
    108             {
+   109    94x          $addresses = $this->hosts instanceof Closure ? ($this->hosts)()->addresses($name) : [];
    110
+   111    94x          if ($addresses === []) {
+   112    88x              return null;
    113                 }
    114
+   115     8x          $four = [];
+   116     8x          $six = [];
    117
+   118     8x          foreach ($addresses as $address) {
+   119     8x              $packed = (string) Config::packed($address);
+   120     8x              $text = (string) Config::canonical($address);
    121
+   122     8x              if (\strlen($packed) === 4) {
+   123     8x                  $four[] = new A($name, 1, 0, $packed, $text);
    124                     } else {
+   125     6x                  $six[] = new Aaaa($name, 28, 0, substr($packed, 0, 16), $text);
    126                     }
    127                 }
    128
+   129     8x          $outcomes = [new Outcome($name, 1, Source::Hosts, records: $four, exists: true), new Outcome($name, 28, Source::Hosts, records: $six, exists: true)];
+   130     8x          $this->reports->question($outcomes[0]);
+   131     8x          $this->reports->question($outcomes[1]);
    132
+   133     8x          return $outcomes;
    134             }
    135
    136             /** @return array{Outcome, Outcome} */
+   137    88x      private function both(string $name, Trace $trace): array
    138             {
+   139    88x          return Families::ask(
+   140    88x              fn(): Outcome|Throwable => $this->family($name, 1, $trace),
+   141    88x              fn(): Outcome|Throwable => $this->family($name, 28, $trace),
+   142    88x          );
    143             }
    144
+   145    88x      private function family(string $name, int $type, Trace $trace): Outcome|Throwable
    146             {
    147                 try {
+   148    88x              return $this->questions->ask($name, $type, $trace);
+   149    22x          } catch (Throwable $thrown) {
+   150    22x              return $thrown;
    151                 }
    152             }
    153
    154             /** @return non-empty-list<string> */
+   155    84x      private static function candidates(string $name, Config $config): array
    156             {
+   157    84x          $suffixed = [];
    158
+   159    84x          foreach ($config->search as $suffix) {
+   160    24x              $candidate = $name . '.' . $suffix;
    161
+   162    24x              if (\strlen($candidate) <= 253) {
+   163    24x                  $suffixed[] = $candidate;
    164                     }
    165                 }
    166
+   167    84x          return substr_count($name, '.') >= $config->ndots ? [$name, ...$suffixed] : [...$suffixed, $name];
    168             }
    169
+   170    24x      private static function decided(Outcome $outcome): bool
    171             {
+   172    24x          return $outcome->records !== [] || $outcome->failure instanceof Throwable;
    173             }
    174
+   175   165x      private static function under(string $name, string $zone): bool
    176             {
+   177   165x          $lower = strtolower($name);
    178
+   179   165x          return $lower === $zone || str_ends_with($lower, '.' . $zone);
    180             }
    181         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
