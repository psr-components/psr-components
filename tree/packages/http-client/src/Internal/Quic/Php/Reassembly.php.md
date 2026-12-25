[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Reassembly.php`

# `packages/http-client/src/Internal/Quic/Php/Reassembly.php`

**100.0%** of lines covered: 54 of 54.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2eb68e9b9c43112d92e7980a9a4b101f58d00f8c/packages/http-client/src/Internal/Quic/Php/Reassembly.php) at `2eb68e9`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-25 | no change | 100.0% | [#89 fix\(http-client\): close four low-severity findings in the PHP QUIC transport](https://github.com/psr-components/psr-components/pull/89) |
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
+    24   694x      public function __construct(private readonly int $limit, private readonly TransportError $code) {}
     25
+    26   628x      public function add(int $offset, string $data): void
     27             {
+    28   628x          $end = $offset + \strlen($data);
     29
+    30   628x          if ($end > $this->readOffset + $this->limit) {
+    31     5x              throw new ProtocolError($this->code, \sprintf('Received data up to offset %d, beyond the %d-byte limit past offset %d. Stop sending beyond the advertised window.', $end, $this->limit, $this->readOffset));
     32                 }
     33
+    34   627x          if ($offset < $this->readOffset) {
+    35    56x              $data = substr($data, $this->readOffset - $offset);
+    36    56x              $offset = $this->readOffset;
     37                 }
     38
+    39   627x          if ('' === $data) {
+    40    57x              return;
     41                 }
     42
+    43   627x          $cursor = $offset;
+    44   627x          $pieces = [];
+    45   627x          $count = \count($this->starts);
+    46   627x          for ($k = $this->firstEndingAfter($offset); $k < $count && $this->starts[$k] < $end; ++$k) {
+    47    41x              $start = $this->starts[$k];
+    48    41x              if ($start > $cursor) {
+    49    32x                  $pieces[$cursor] = substr($data, $cursor - $offset, $start - $cursor);
     50                     }
+    51    41x              $cursor = $start + \strlen($this->segments[$start]);
     52                 }
+    53   627x          if ($cursor < $end) {
+    54   627x              $pieces[$cursor] = substr($data, $cursor - $offset);
     55                 }
     56
+    57   627x          foreach ($pieces as $start => $piece) {
+    58   627x              $this->insert($start, $piece);
     59                 }
     60             }
     61
+    62   602x      public function read(): string
     63             {
+    64   602x          $out = '';
+    65   602x          $taken = 0;
+    66   602x          foreach ($this->starts as $start) {
+    67   602x              if ($start !== $this->readOffset) {
+    68    43x                  break;
     69                     }
+    70   601x              $segment = $this->segments[$start];
+    71   601x              unset($this->segments[$start]);
+    72   601x              $out .= $segment;
+    73   601x              $this->readOffset += \strlen($segment);
+    74   601x              ++$taken;
     75                 }
+    76   602x          array_splice($this->starts, 0, $taken);
+    77   602x          $this->buffered -= \strlen($out);
     78
+    79   602x          return $out;
     80             }
     81
+    82   569x      public function readOffset(): int
     83             {
+    84   569x          return $this->readOffset;
     85             }
     86
+    87    71x      public function buffered(): int
     88             {
+    89    71x          return $this->buffered;
     90             }
     91
+    92   627x      private function insert(int $start, string $piece): void
     93             {
+    94   627x          $index = $this->firstEndingAfter($start);
+    95   627x          $previous = $index - 1;
     96
+    97   627x          if ($previous >= 0 && $this->starts[$previous] + \strlen($this->segments[$this->starts[$previous]]) === $start) {
+    98   123x              $this->segments[$this->starts[$previous]] .= $piece;
     99                 } else {
+   100   627x              if (\count($this->starts) >= self::MAX_SEGMENTS) {
+   101     5x                  throw new ProtocolError($this->code, \sprintf('The peer sent more than %d separate out-of-order fragments. Send data in order or fill gaps before sending further ahead.', self::MAX_SEGMENTS));
    102                     }
+   103   627x              array_splice($this->starts, $index, 0, [$start]);
+   104   627x              $this->segments[$start] = $piece;
    105                 }
    106
+   107   627x          $this->buffered += \strlen($piece);
    108             }
    109
+   110   627x      private function firstEndingAfter(int $offset): int
    111             {
+   112   627x          $low = 0;
+   113   627x          $high = \count($this->starts);
+   114   627x          while ($low < $high) {
+   115   136x              $mid = ($low + $high) >> 1;
+   116   136x              $start = $this->starts[$mid];
+   117   136x              if ($start + \strlen($this->segments[$start]) > $offset) {
+   118    53x                  $high = $mid;
    119                     } else {
+   120   128x                  $low = $mid + 1;
    121                     }
    122                 }
    123
+   124   627x          return $low;
    125             }
    126         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
