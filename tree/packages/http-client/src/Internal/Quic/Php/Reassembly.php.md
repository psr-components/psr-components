[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Reassembly.php`

# `packages/http-client/src/Internal/Quic/Php/Reassembly.php`

**100.0%** of lines covered: 54 of 54.

[View on GitHub](https://github.com/psr-components/psr-components/blob/715b9508118504c29e845c67e083abcbbdbef31f/packages/http-client/src/Internal/Quic/Php/Reassembly.php) at `715b950`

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
+    24   703x      public function __construct(private readonly int $limit, private readonly TransportError $code) {}
     25
+    26   637x      public function add(int $offset, string $data): void
     27             {
+    28   637x          $end = $offset + \strlen($data);
     29
+    30   637x          if ($end > $this->readOffset + $this->limit) {
+    31     5x              throw new ProtocolError($this->code, \sprintf('Received data up to offset %d, beyond the %d-byte limit past offset %d. Stop sending beyond the advertised window.', $end, $this->limit, $this->readOffset));
     32                 }
     33
+    34   636x          if ($offset < $this->readOffset) {
+    35    61x              $data = substr($data, $this->readOffset - $offset);
+    36    61x              $offset = $this->readOffset;
     37                 }
     38
+    39   636x          if ('' === $data) {
+    40    62x              return;
     41                 }
     42
+    43   636x          $cursor = $offset;
+    44   636x          $pieces = [];
+    45   636x          $count = \count($this->starts);
+    46   636x          for ($k = $this->firstEndingAfter($offset); $k < $count && $this->starts[$k] < $end; ++$k) {
+    47    46x              $start = $this->starts[$k];
+    48    46x              if ($start > $cursor) {
+    49    35x                  $pieces[$cursor] = substr($data, $cursor - $offset, $start - $cursor);
     50                     }
+    51    46x              $cursor = $start + \strlen($this->segments[$start]);
     52                 }
+    53   636x          if ($cursor < $end) {
+    54   636x              $pieces[$cursor] = substr($data, $cursor - $offset);
     55                 }
     56
+    57   636x          foreach ($pieces as $start => $piece) {
+    58   636x              $this->insert($start, $piece);
     59                 }
     60             }
     61
+    62   611x      public function read(): string
     63             {
+    64   611x          $out = '';
+    65   611x          $taken = 0;
+    66   611x          foreach ($this->starts as $start) {
+    67   611x              if ($start !== $this->readOffset) {
+    68    47x                  break;
     69                     }
+    70   610x              $segment = $this->segments[$start];
+    71   610x              unset($this->segments[$start]);
+    72   610x              $out .= $segment;
+    73   610x              $this->readOffset += \strlen($segment);
+    74   610x              ++$taken;
     75                 }
+    76   611x          array_splice($this->starts, 0, $taken);
+    77   611x          $this->buffered -= \strlen($out);
     78
+    79   611x          return $out;
     80             }
     81
+    82   578x      public function readOffset(): int
     83             {
+    84   578x          return $this->readOffset;
     85             }
     86
+    87    79x      public function buffered(): int
     88             {
+    89    79x          return $this->buffered;
     90             }
     91
+    92   636x      private function insert(int $start, string $piece): void
     93             {
+    94   636x          $index = $this->firstEndingAfter($start);
+    95   636x          $previous = $index - 1;
     96
+    97   636x          if ($previous >= 0 && $this->starts[$previous] + \strlen($this->segments[$this->starts[$previous]]) === $start) {
+    98   126x              $this->segments[$this->starts[$previous]] .= $piece;
     99                 } else {
+   100   636x              if (\count($this->starts) >= self::MAX_SEGMENTS) {
+   101     5x                  throw new ProtocolError($this->code, \sprintf('The peer sent more than %d separate out-of-order fragments. Send data in order or fill gaps before sending further ahead.', self::MAX_SEGMENTS));
    102                     }
+   103   636x              array_splice($this->starts, $index, 0, [$start]);
+   104   636x              $this->segments[$start] = $piece;
    105                 }
    106
+   107   636x          $this->buffered += \strlen($piece);
    108             }
    109
+   110   636x      private function firstEndingAfter(int $offset): int
    111             {
+   112   636x          $low = 0;
+   113   636x          $high = \count($this->starts);
+   114   636x          while ($low < $high) {
+   115   141x              $mid = ($low + $high) >> 1;
+   116   141x              $start = $this->starts[$mid];
+   117   141x              if ($start + \strlen($this->segments[$start]) > $offset) {
+   118    59x                  $high = $mid;
    119                     } else {
+   120   131x                  $low = $mid + 1;
    121                     }
    122                 }
    123
+   124   636x          return $low;
    125             }
    126         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
