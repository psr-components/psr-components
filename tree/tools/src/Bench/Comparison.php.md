[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [Bench](README.md) / `Comparison.php`

# `tools/src/Bench/Comparison.php`

**100.0%** of lines covered: 79 of 79.

[View on GitHub](https://github.com/psr-components/psr-components/blob/bc864b6bf7be4d46b5e7267a30e10f30aecc71a9/tools/src/Bench/Comparison.php) at `bc864b6`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    18    16x      private function __construct(private array $fastest, private array $names, private array $namespaces) {}
     19
+    20    21x      public static function fromXml(string $xml): self
     21             {
+    22    21x          $document = new DOMDocument();
+    23    21x          $previous = libxml_use_internal_errors(true);
+    24    21x          $loaded = $xml !== '' && $document->loadXML($xml);
+    25    21x          libxml_clear_errors();
+    26    21x          libxml_use_internal_errors($previous);
     27
+    28    21x          if (!$loaded) {
+    29     2x              throw new RuntimeException('The benchmark report is not valid XML.');
     30                 }
     31
+    32    19x          $results = [];
+    33    19x          $names = [];
+    34    19x          $namespaces = [];
     35
+    36    19x          foreach ($document->getElementsByTagName('variant') as $variant) {
+    37    18x              $subject = $variant->parentNode;
+    38    18x              $benchmark = $subject?->parentNode;
+    39    18x              $class = ltrim($benchmark instanceof DOMElement ? $benchmark->getAttribute('class') : '', '\\');
+    40    18x              $method = $subject instanceof DOMElement ? $subject->getAttribute('name') : '';
+    41    18x              $key = "{$class}::{$method}";
+    42    18x              $segments = explode('\\', $class);
+    43    18x              $short = array_pop($segments);
+    44    18x              $root = array_search('Benchmarks', $segments, true);
+    45    18x              $namespace = $root === false ? '' : implode('\\', array_slice($segments, $root + 1));
+    46    18x              $name = ($namespace === '' ? '' : $namespace . '\\') . "{$short}::{$method}";
+    47    18x              $names[$key] = $name;
+    48    18x              $namespaces[$key] = $namespace;
+    49    18x              $set = $variant->getElementsByTagName('parameter-set')->item(0)?->getAttribute('name') ?? '';
+    50    18x              $times = [];
     51
+    52    18x              foreach ($variant->getElementsByTagName('iteration') as $iteration) {
+    53    17x                  $times[] = (float) $iteration->getAttribute('time-avg');
     54                     }
     55
+    56    18x              if ($times === []) {
+    57     1x                  throw new RuntimeException("{$name} ({$set}) has no iterations.");
     58                     }
     59
+    60    17x              $best = min($times);
     61
+    62    17x              if ($best <= 0.0) {
+    63     1x                  throw new RuntimeException("{$name} ({$set}) has a time that is not positive.");
     64                     }
     65
+    66    16x              $results[$key][$set] = $best;
     67                 }
     68
+    69    17x          if ($results === []) {
+    70     1x              throw new RuntimeException('The benchmark report has no results; check that phpbench found the benchmarks.');
     71                 }
     72
+    73    16x          return new self($results, $names, $namespaces);
     74             }
     75
     76             /**
     77              * @param array<string, list<string>> $competitors
     78              * @param list<string> $reported
     79              * @return list<string>
     80              */
+    81    11x      public function failures(array $competitors, string $candidate, float $limit, array $reported = []): array
     82             {
+    83    11x          $missing = [];
+    84    11x          $slow = [];
     85
+    86    11x          foreach ($this->fastest as $subject => $implementations) {
+    87    11x              $rivals = $competitors[$this->segment($subject)] ?? [];
     88
+    89    11x              if ($rivals === [] || in_array($subject, $reported, true)) {
+    90     7x                  continue;
     91                     }
     92
+    93     9x              $fastest = null;
     94
+    95     9x              foreach ($rivals as $rival) {
+    96     9x                  if (array_key_exists($rival, $implementations) && ($fastest === null || $implementations[$rival] < $implementations[$fastest])) {
+    97     9x                      $fastest = $rival;
     98                         }
     99                     }
    100
+   101     9x              if ($fastest === null || !array_key_exists($candidate, $implementations)) {
+   102     1x                  $absent = [...array_key_exists($candidate, $implementations) ? [] : [$candidate], ...$fastest === null ? $rivals : []];
+   103     1x                  $missing[] = sprintf('%s has no %s results; a gated subject needs "%s" and %s results.', $this->names[$subject], self::either($absent), $candidate, self::either($rivals));
    104
+   105     1x                  continue;
    106                     }
    107
+   108     9x              $ratio = $implementations[$candidate] / $implementations[$fastest];
    109
+   110     9x              if ($ratio > $limit) {
+   111     8x                  $slow[] = sprintf("%s: %s takes %.2fx %s's time (limit %.2fx).", $this->names[$subject], $candidate, $ratio, $fastest, $limit);
    112                     }
    113                 }
    114
+   115    11x          return [...$missing, ...$slow];
    116             }
    117
    118             /** @param list<string> $namespaces */
+   119     1x      public function covers(array $namespaces): bool
    120             {
+   121     1x          return array_any(array_keys($this->fastest), fn(string $subject): bool => in_array($this->segment($subject), $namespaces, true));
    122             }
    123
+   124     4x      public function table(string ...$baselines): string
    125             {
+   126     4x          $table = '';
    127
+   128     4x          foreach ($this->fastest as $subject => $implementations) {
+   129     4x              $base = null;
    130
+   131     4x              foreach ($baselines as $baseline) {
+   132     4x                  if (array_key_exists($baseline, $implementations)) {
+   133     3x                      $base = $implementations[$baseline];
    134
+   135     3x                      break;
    136                         }
    137                     }
    138
+   139     4x              if ($base === null) {
+   140     1x                  throw new RuntimeException(sprintf('%s has no %s results.', $this->names[$subject], self::either(array_values($baselines))));
    141                     }
    142
+   143     3x              $table .= $this->names[$subject] . PHP_EOL;
+   144     3x              $width = array_reduce(array_keys($implementations), static fn(int $widest, string $name): int => max($widest, strlen($name) + 2), 16);
    145
+   146     3x              foreach ($implementations as $implementation => $time) {
+   147     3x                  $table .= sprintf("  %-{$width}s%8.3fμs  %.2fx", $implementation, $time, $time / $base) . PHP_EOL;
    148                     }
    149                 }
    150
+   151     3x          return $table;
    152             }
    153
+   154     1x      public function has(string $subject, string $implementation): bool
    155             {
+   156     1x          return array_key_exists($implementation, $this->fastest[$subject] ?? []);
    157             }
    158
+   159     1x      public function name(string $subject): ?string
    160             {
+   161     1x          return $this->names[$subject] ?? null;
    162             }
    163
+   164    11x      private function segment(string $subject): string
    165             {
+   166    11x          return explode('\\', $this->namespaces[$subject] ?? '')[0];
    167             }
    168
    169             /** @param list<string> $names */
+   170     2x      private static function either(array $names): string
    171             {
+   172     2x          $quoted = array_map(static fn(string $name): string => "\"{$name}\"", $names);
+   173     2x          $last = array_pop($quoted);
    174
+   175     2x          return match (count($quoted)) {
+   176     2x              0 => (string) $last,
+   177     2x              1 => "{$quoted[0]} or {$last}",
+   178     2x              default => implode(', ', $quoted) . ", or {$last}",
    179                 };
    180             }
    181         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
