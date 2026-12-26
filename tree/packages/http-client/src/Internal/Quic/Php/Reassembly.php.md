[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Reassembly.php`

# `packages/http-client/src/Internal/Quic/Php/Reassembly.php`

**100.0%** of lines covered: 54 of 54.

[View on GitHub](https://github.com/psr-components/psr-components/blob/393411d837da80d38563b9da83da764e48798f13/packages/http-client/src/Internal/Quic/Php/Reassembly.php) at `393411d`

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
+    24   717x      public function __construct(private readonly int $limit, private readonly TransportError $code) {}
     25
+    26   648x      public function add(int $offset, string $data): void
     27             {
+    28   648x          $end = $offset + \strlen($data);
     29
+    30   648x          if ($end > $this->readOffset + $this->limit) {
+    31     5x              throw new ProtocolError($this->code, \sprintf('Received data up to offset %d, beyond the %d-byte limit past offset %d. Stop sending beyond the advertised window.', $end, $this->limit, $this->readOffset));
     32                 }
     33
+    34   647x          if ($offset < $this->readOffset) {
+    35    61x              $data = substr($data, $this->readOffset - $offset);
+    36    61x              $offset = $this->readOffset;
     37                 }
     38
+    39   647x          if ('' === $data) {
+    40    62x              return;
     41                 }
     42
+    43   647x          $cursor = $offset;
+    44   647x          $pieces = [];
+    45   647x          $count = \count($this->starts);
+    46   647x          for ($k = $this->firstEndingAfter($offset); $k < $count && $this->starts[$k] < $end; ++$k) {
+    47    46x              $start = $this->starts[$k];
+    48    46x              if ($start > $cursor) {
+    49    35x                  $pieces[$cursor] = substr($data, $cursor - $offset, $start - $cursor);
     50                     }
+    51    46x              $cursor = $start + \strlen($this->segments[$start]);
     52                 }
+    53   647x          if ($cursor < $end) {
+    54   647x              $pieces[$cursor] = substr($data, $cursor - $offset);
     55                 }
     56
+    57   647x          foreach ($pieces as $start => $piece) {
+    58   647x              $this->insert($start, $piece);
     59                 }
     60             }
     61
+    62   640x      public function read(): string
     63             {
+    64   640x          $out = '';
+    65   640x          $taken = 0;
+    66   640x          foreach ($this->starts as $start) {
+    67   632x              if ($start !== $this->readOffset) {
+    68    54x                  break;
     69                     }
+    70   626x              $segment = $this->segments[$start];
+    71   626x              unset($this->segments[$start]);
+    72   626x              $out .= $segment;
+    73   626x              $this->readOffset += \strlen($segment);
+    74   626x              ++$taken;
     75                 }
+    76   640x          array_splice($this->starts, 0, $taken);
+    77   640x          $this->buffered -= \strlen($out);
     78
+    79   640x          return $out;
     80             }
     81
+    82   600x      public function readOffset(): int
     83             {
+    84   600x          return $this->readOffset;
     85             }
     86
+    87    79x      public function buffered(): int
     88             {
+    89    79x          return $this->buffered;
     90             }
     91
+    92   647x      private function insert(int $start, string $piece): void
     93             {
+    94   647x          $index = $this->firstEndingAfter($start);
+    95   647x          $previous = $index - 1;
     96
+    97   647x          if ($previous >= 0 && $this->starts[$previous] + \strlen($this->segments[$this->starts[$previous]]) === $start) {
+    98   126x              $this->segments[$this->starts[$previous]] .= $piece;
     99                 } else {
+   100   647x              if (\count($this->starts) >= self::MAX_SEGMENTS) {
+   101     5x                  throw new ProtocolError($this->code, \sprintf('The peer sent more than %d separate out-of-order fragments. Send data in order or fill gaps before sending further ahead.', self::MAX_SEGMENTS));
    102                     }
+   103   647x              array_splice($this->starts, $index, 0, [$start]);
+   104   647x              $this->segments[$start] = $piece;
    105                 }
    106
+   107   647x          $this->buffered += \strlen($piece);
    108             }
    109
+   110   647x      private function firstEndingAfter(int $offset): int
    111             {
+   112   647x          $low = 0;
+   113   647x          $high = \count($this->starts);
+   114   647x          while ($low < $high) {
+   115   142x              $mid = ($low + $high) >> 1;
+   116   142x              $start = $this->starts[$mid];
+   117   142x              if ($start + \strlen($this->segments[$start]) > $offset) {
+   118    59x                  $high = $mid;
    119                     } else {
+   120   131x                  $low = $mid + 1;
    121                     }
    122                 }
    123
+   124   647x          return $low;
    125             }
    126         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
