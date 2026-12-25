[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Reassembly.php`

# `packages/http-client/src/Internal/Quic/Php/Reassembly.php`

**100.0%** of lines covered: 58 of 58.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c7ba8172daf529ca251b13a078ff06439fe92171/packages/http-client/src/Internal/Quic/Php/Reassembly.php) at `c7ba817`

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
+    24   671x      public function __construct(private readonly int $limit, private readonly TransportError $code) {}
     25
+    26   605x      public function add(int $offset, string $data): void
     27             {
+    28   605x          $end = $offset + \strlen($data);
     29
+    30   605x          if ($end > $this->readOffset + $this->limit) {
+    31     5x              throw new ProtocolError($this->code, \sprintf('Received data up to offset %d, beyond the %d-byte limit past offset %d. Stop sending beyond the advertised window.', $end, $this->limit, $this->readOffset));
     32                 }
     33
+    34   604x          if ($offset < $this->readOffset) {
+    35    55x              $data = substr($data, $this->readOffset - $offset);
+    36    55x              $offset = $this->readOffset;
     37                 }
     38
+    39   604x          if ('' === $data) {
+    40    56x              return;
     41                 }
     42
+    43   604x          $cursor = $offset;
+    44   604x          $pieces = [];
+    45   604x          $count = \count($this->starts);
+    46   604x          for ($k = $this->firstEndingAfter($offset); $k < $count && $this->starts[$k] < $end; ++$k) {
+    47    41x              $start = $this->starts[$k];
+    48    41x              if ($start > $cursor) {
+    49    32x                  $pieces[$cursor] = substr($data, $cursor - $offset, $start - $cursor);
     50                     }
+    51    41x              $cursor = $start + \strlen($this->segments[$start]);
     52                 }
+    53   604x          if ($cursor < $end) {
+    54   604x              $pieces[$cursor] = substr($data, $cursor - $offset);
     55                 }
     56
+    57   604x          foreach ($pieces as $start => $piece) {
+    58   604x              $this->insert($start, $piece);
     59                 }
     60             }
     61
+    62   584x      public function read(): string
     63             {
+    64   584x          $out = '';
+    65   584x          $taken = 0;
+    66   584x          foreach ($this->starts as $start) {
+    67   584x              if ($start !== $this->readOffset) {
+    68    43x                  break;
     69                     }
+    70   583x              $segment = $this->segments[$start];
+    71   583x              unset($this->segments[$start]);
+    72   583x              $out .= $segment;
+    73   583x              $this->readOffset += \strlen($segment);
+    74   583x              ++$taken;
     75                 }
+    76   584x          array_splice($this->starts, 0, $taken);
+    77   584x          $this->buffered -= \strlen($out);
     78
+    79   584x          return $out;
     80             }
     81
+    82   554x      public function readOffset(): int
     83             {
+    84   554x          return $this->readOffset;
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
+   106   604x      private function insert(int $start, string $piece): void
    107             {
+   108   604x          $index = $this->firstEndingAfter($start);
+   109   604x          $previous = $index - 1;
    110
+   111   604x          if ($previous >= 0 && $this->starts[$previous] + \strlen($this->segments[$this->starts[$previous]]) === $start) {
+   112   122x              $this->segments[$this->starts[$previous]] .= $piece;
    113                 } else {
+   114   604x              if (\count($this->starts) >= self::MAX_SEGMENTS) {
+   115     5x                  throw new ProtocolError($this->code, \sprintf('The peer sent more than %d separate out-of-order fragments. Send data in order or fill gaps before sending further ahead.', self::MAX_SEGMENTS));
    116                     }
+   117   604x              array_splice($this->starts, $index, 0, [$start]);
+   118   604x              $this->segments[$start] = $piece;
    119                 }
    120
+   121   604x          $this->buffered += \strlen($piece);
    122             }
    123
+   124   604x      private function firstEndingAfter(int $offset): int
    125             {
+   126   604x          $low = 0;
+   127   604x          $high = \count($this->starts);
+   128   604x          while ($low < $high) {
+   129   133x              $mid = ($low + $high) >> 1;
+   130   133x              $start = $this->starts[$mid];
+   131   133x              if ($start + \strlen($this->segments[$start]) > $offset) {
+   132    53x                  $high = $mid;
    133                     } else {
+   134   125x                  $low = $mid + 1;
    135                     }
    136                 }
    137
+   138   604x          return $low;
    139             }
    140         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
