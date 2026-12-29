[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [Bench](README.md) / `Comparison.php`

# `tools/src/Bench/Comparison.php`

**100.0%** of lines covered: 82 of 82.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c86345e0c1db9c3e4799c3edba13649fc3b8766c/tools/src/Bench/Comparison.php) at `c86345e`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-29 | no change | 100.0% | [#106 feat\(async\): add sockets, TLS, UDP and signals](https://github.com/psr-components/psr-components/pull/106) |
| 2026-12-23 | no change | 100.0% | [#66 feat\(http-client\): run the QUIC transport for HTTP/3 in the optional psr\_http extension](https://github.com/psr-components/psr-components/pull/66) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Tools\Bench;
      6
      7         use DOMDocument;
      8         use DOMElement;
      9         use RuntimeException;
     10
     11         final readonly class Comparison
     12         {
     13             /**
     14              * @param array<string, array<string, float>> $fastest
     15              * @param array<string, string> $names
     16              * @param array<string, string> $namespaces
     17              */
+    18    19x      private function __construct(private array $fastest, private array $names, private array $namespaces) {}
     19
+    20    25x      public static function fromXml(string $xml): self
     21             {
+    22    25x          $document = new DOMDocument();
+    23    25x          $previous = libxml_use_internal_errors(true);
+    24    25x          $loaded = $xml !== '' && $document->loadXML($xml);
+    25    25x          libxml_clear_errors();
+    26    25x          libxml_use_internal_errors($previous);
     27
+    28    25x          if (!$loaded) {
+    29     2x              throw new RuntimeException('The benchmark report is not valid XML.');
     30                 }
     31
+    32    23x          $results = [];
+    33    23x          $names = [];
+    34    23x          $namespaces = [];
     35
+    36    23x          foreach ($document->getElementsByTagName('variant') as $variant) {
+    37    22x              $subject = $variant->parentNode;
+    38    22x              $benchmark = $subject?->parentNode;
+    39    22x              $set = $variant->getElementsByTagName('parameter-set')->item(0)?->getAttribute('name') ?? '';
     40
+    41    22x              if ($set === '') {
+    42     4x                  continue;
     43                     }
     44
+    45    21x              $class = ltrim($benchmark instanceof DOMElement ? $benchmark->getAttribute('class') : '', '\\');
+    46    21x              $method = $subject instanceof DOMElement ? $subject->getAttribute('name') : '';
+    47    21x              $key = "{$class}::{$method}";
+    48    21x              $segments = explode('\\', $class);
+    49    21x              $short = array_pop($segments);
+    50    21x              $root = array_search('Benchmarks', $segments, true);
+    51    21x              $namespace = $root === false ? '' : implode('\\', array_slice($segments, $root + 1));
+    52    21x              $name = ($namespace === '' ? '' : $namespace . '\\') . "{$short}::{$method}";
+    53    21x              $names[$key] = $name;
+    54    21x              $namespaces[$key] = $namespace;
+    55    21x              $times = [];
     56
+    57    21x              foreach ($variant->getElementsByTagName('iteration') as $iteration) {
+    58    20x                  $times[] = (float) $iteration->getAttribute('time-avg');
     59                     }
     60
+    61    21x              if ($times === []) {
+    62     1x                  throw new RuntimeException("{$name} ({$set}) has no iterations.");
     63                     }
     64
+    65    20x              $best = min($times);
     66
+    67    20x              if ($best <= 0.0) {
+    68     1x                  throw new RuntimeException("{$name} ({$set}) has a time that is not positive.");
     69                     }
     70
+    71    19x              $results[$key][$set] = $best;
     72                 }
     73
+    74    21x          if ($results === []) {
+    75     2x              throw new RuntimeException('The benchmark report has no results; check that phpbench found the benchmarks.');
     76                 }
     77
+    78    19x          return new self($results, $names, $namespaces);
     79             }
     80
     81             /**
     82              * @param array<string, list<string>> $competitors
     83              * @param list<string> $reported
     84              * @return list<string>
     85              */
+    86    13x      public function failures(array $competitors, string $candidate, float $limit, array $reported = []): array
     87             {
+    88    13x          $missing = [];
+    89    13x          $slow = [];
     90
+    91    13x          foreach ($this->fastest as $subject => $implementations) {
+    92    13x              $rivals = $competitors[$this->segment($subject)] ?? [];
     93
+    94    13x              if ($rivals === [] || in_array($subject, $reported, true)) {
+    95     7x                  continue;
     96                     }
     97
+    98    11x              $fastest = null;
     99
+   100    11x              foreach ($rivals as $rival) {
+   101    11x                  if (array_key_exists($rival, $implementations) && ($fastest === null || $implementations[$rival] < $implementations[$fastest])) {
+   102    11x                      $fastest = $rival;
    103                         }
    104                     }
    105
+   106    11x              if ($fastest === null || !array_key_exists($candidate, $implementations)) {
+   107     1x                  $absent = [...array_key_exists($candidate, $implementations) ? [] : [$candidate], ...$fastest === null ? $rivals : []];
+   108     1x                  $missing[] = sprintf('%s has no %s results; a gated subject needs "%s" and %s results.', $this->names[$subject], self::either($absent), $candidate, self::either($rivals));
    109
+   110     1x                  continue;
    111                     }
    112
+   113    11x              $ratio = $implementations[$candidate] / $implementations[$fastest];
    114
+   115    11x              if ($ratio > $limit) {
+   116     9x                  $slow[] = sprintf("%s: %s takes %.2fx %s's time (limit %.2fx).", $this->names[$subject], $candidate, $ratio, $fastest, $limit);
    117                     }
    118                 }
    119
+   120    13x          return [...$missing, ...$slow];
    121             }
    122
    123             /** @param list<string> $namespaces */
+   124     3x      public function covers(array $namespaces): bool
    125             {
+   126     3x          return array_any(array_keys($this->fastest), fn(string $subject): bool => in_array($this->segment($subject), $namespaces, true));
    127             }
    128
+   129     1x      public function ran(string $class): bool
    130             {
+   131     1x          return array_any(array_keys($this->fastest), static fn(string $subject): bool => str_starts_with($subject, $class . '::'));
    132             }
    133
+   134     6x      public function table(string ...$baselines): string
    135             {
+   136     6x          $table = '';
    137
+   138     6x          foreach ($this->fastest as $subject => $implementations) {
+   139     6x              $base = null;
    140
+   141     6x              foreach ($baselines as $baseline) {
+   142     6x                  if (array_key_exists($baseline, $implementations)) {
+   143     5x                      $base = $implementations[$baseline];
    144
+   145     5x                      break;
    146                         }
    147                     }
    148
+   149     6x              if ($base === null) {
+   150     1x                  throw new RuntimeException(sprintf('%s has no %s results.', $this->names[$subject], self::either(array_values($baselines))));
    151                     }
    152
+   153     5x              $table .= $this->names[$subject] . PHP_EOL;
+   154     5x              $width = array_reduce(array_keys($implementations), static fn(int $widest, string $name): int => max($widest, strlen($name) + 2), 16);
    155
+   156     5x              foreach ($implementations as $implementation => $time) {
+   157     5x                  $table .= sprintf("  %-{$width}s%8.3fμs  %.2fx", $implementation, $time, $time / $base) . PHP_EOL;
    158                     }
    159                 }
    160
+   161     5x          return $table;
    162             }
    163
+   164     3x      public function has(string $subject, string $implementation): bool
    165             {
+   166     3x          return array_key_exists($implementation, $this->fastest[$subject] ?? []);
    167             }
    168
+   169     2x      public function name(string $subject): ?string
    170             {
+   171     2x          return $this->names[$subject] ?? null;
    172             }
    173
+   174    13x      private function segment(string $subject): string
    175             {
+   176    13x          return explode('\\', $this->namespaces[$subject] ?? '')[0];
    177             }
    178
    179             /** @param list<string> $names */
+   180     2x      private static function either(array $names): string
    181             {
+   182     2x          $quoted = array_map(static fn(string $name): string => "\"{$name}\"", $names);
+   183     2x          $last = array_pop($quoted);
    184
+   185     2x          return match (count($quoted)) {
+   186     2x              0 => (string) $last,
+   187     2x              1 => "{$quoted[0]} or {$last}",
+   188     2x              default => implode(', ', $quoted) . ", or {$last}",
    189                 };
    190             }
    191         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
