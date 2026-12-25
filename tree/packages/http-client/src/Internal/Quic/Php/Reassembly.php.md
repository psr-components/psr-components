[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Reassembly.php`

# `packages/http-client/src/Internal/Quic/Php/Reassembly.php`

**100.0%** of lines covered: 58 of 58.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2e4609a58424950c989b516974082310dd1314fc/packages/http-client/src/Internal/Quic/Php/Reassembly.php) at `2e4609a`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-23 | no change | 100.0% | [#62 fix\(http-client\): tighten QUIC stream resets, probes and ACKs, and the TLS suite list](https://github.com/psr-components/psr-components/pull/62) |
| 2026-12-21 | added | 100.0% | [#55 feat\(http-client\): QUIC v1 transport in PHP for HTTP/3](https://github.com/psr-components/psr-components/pull/55) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Quic\Php;
      6
      7         /**
      8          * @internal
      9          */
     10         final class Reassembly
     11         {
     12             public const int MAX_SEGMENTS = 4096;
     13
     14             private int $readOffset = 0;
     15
     16             private int $buffered = 0;
     17
     18             /** @var list<int> */
     19             private array $starts = [];
     20
     21             /** @var array<int, string> */
     22             private array $segments = [];
     23
+    24   664x      public function __construct(private readonly int $limit, private readonly TransportError $code) {}
     25
+    26   598x      public function add(int $offset, string $data): void
     27             {
+    28   598x          $end = $offset + \strlen($data);
     29
+    30   598x          if ($end > $this->readOffset + $this->limit) {
+    31     5x              throw new ProtocolError($this->code, \sprintf('Received data up to offset %d, beyond the %d-byte limit past offset %d. Stop sending beyond the advertised window.', $end, $this->limit, $this->readOffset));
     32                 }
     33
+    34   597x          if ($offset < $this->readOffset) {
+    35    56x              $data = substr($data, $this->readOffset - $offset);
+    36    56x              $offset = $this->readOffset;
     37                 }
     38
+    39   597x          if ('' === $data) {
+    40    57x              return;
     41                 }
     42
+    43   597x          $cursor = $offset;
+    44   597x          $pieces = [];
+    45   597x          $count = \count($this->starts);
+    46   597x          for ($k = $this->firstEndingAfter($offset); $k < $count && $this->starts[$k] < $end; ++$k) {
+    47    41x              $start = $this->starts[$k];
+    48    41x              if ($start > $cursor) {
+    49    32x                  $pieces[$cursor] = substr($data, $cursor - $offset, $start - $cursor);
     50                     }
+    51    41x              $cursor = $start + \strlen($this->segments[$start]);
     52                 }
+    53   597x          if ($cursor < $end) {
+    54   597x              $pieces[$cursor] = substr($data, $cursor - $offset);
     55                 }
     56
+    57   597x          foreach ($pieces as $start => $piece) {
+    58   597x              $this->insert($start, $piece);
     59                 }
     60             }
     61
+    62   577x      public function read(): string
     63             {
+    64   577x          $out = '';
+    65   577x          $taken = 0;
+    66   577x          foreach ($this->starts as $start) {
+    67   577x              if ($start !== $this->readOffset) {
+    68    42x                  break;
     69                     }
+    70   576x              $segment = $this->segments[$start];
+    71   576x              unset($this->segments[$start]);
+    72   576x              $out .= $segment;
+    73   576x              $this->readOffset += \strlen($segment);
+    74   576x              ++$taken;
     75                 }
+    76   577x          array_splice($this->starts, 0, $taken);
+    77   577x          $this->buffered -= \strlen($out);
     78
+    79   577x          return $out;
     80             }
     81
+    82   547x      public function readOffset(): int
     83             {
+    84   547x          return $this->readOffset;
     85             }
     86
     87             /**
     88              * @return list<array{int, int}>
     89              */
+    90    59x      public function ranges(): array
     91             {
+    92    59x          $ranges = [[0, $this->readOffset]];
     93
+    94    59x          foreach ($this->starts as $start) {
+    95     7x              $ranges[] = [$start, $start + \strlen($this->segments[$start])];
     96                 }
     97
+    98    59x          return $ranges;
     99             }
    100
+   101    71x      public function buffered(): int
    102             {
+   103    71x          return $this->buffered;
    104             }
    105
+   106   597x      private function insert(int $start, string $piece): void
    107             {
+   108   597x          $index = $this->firstEndingAfter($start);
+   109   597x          $previous = $index - 1;
    110
+   111   597x          if ($previous >= 0 && $this->starts[$previous] + \strlen($this->segments[$this->starts[$previous]]) === $start) {
+   112   121x              $this->segments[$this->starts[$previous]] .= $piece;
    113                 } else {
+   114   597x              if (\count($this->starts) >= self::MAX_SEGMENTS) {
+   115     5x                  throw new ProtocolError($this->code, \sprintf('The peer sent more than %d separate out-of-order fragments. Send data in order or fill gaps before sending further ahead.', self::MAX_SEGMENTS));
    116                     }
+   117   597x              array_splice($this->starts, $index, 0, [$start]);
+   118   597x              $this->segments[$start] = $piece;
    119                 }
    120
+   121   597x          $this->buffered += \strlen($piece);
    122             }
    123
+   124   597x      private function firstEndingAfter(int $offset): int
    125             {
+   126   597x          $low = 0;
+   127   597x          $high = \count($this->starts);
+   128   597x          while ($low < $high) {
+   129   132x              $mid = ($low + $high) >> 1;
+   130   132x              $start = $this->starts[$mid];
+   131   132x              if ($start + \strlen($this->segments[$start]) > $offset) {
+   132    52x                  $high = $mid;
    133                     } else {
+   134   124x                  $low = $mid + 1;
    135                     }
    136                 }
    137
+   138   597x          return $low;
    139             }
    140         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
