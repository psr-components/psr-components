[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Reassembly.php`

# `packages/http-client/src/Internal/Quic/Php/Reassembly.php`

**100.0%** of lines covered: 54 of 54.

[View on GitHub](https://github.com/psr-components/psr-components/blob/5ff0aaf89540e8647b1a402976094ffea830cc80/packages/http-client/src/Internal/Quic/Php/Reassembly.php) at `5ff0aaf`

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
+    24   721x      public function __construct(private readonly int $limit, private readonly TransportError $code) {}
     25
+    26   652x      public function add(int $offset, string $data): void
     27             {
+    28   652x          $end = $offset + \strlen($data);
     29
+    30   652x          if ($end > $this->readOffset + $this->limit) {
+    31     5x              throw new ProtocolError($this->code, \sprintf('Received data up to offset %d, beyond the %d-byte limit past offset %d. Stop sending beyond the advertised window.', $end, $this->limit, $this->readOffset));
     32                 }
     33
+    34   651x          if ($offset < $this->readOffset) {
+    35    64x              $data = substr($data, $this->readOffset - $offset);
+    36    64x              $offset = $this->readOffset;
     37                 }
     38
+    39   651x          if ('' === $data) {
+    40    65x              return;
     41                 }
     42
+    43   651x          $cursor = $offset;
+    44   651x          $pieces = [];
+    45   651x          $count = \count($this->starts);
+    46   651x          for ($k = $this->firstEndingAfter($offset); $k < $count && $this->starts[$k] < $end; ++$k) {
+    47    45x              $start = $this->starts[$k];
+    48    45x              if ($start > $cursor) {
+    49    35x                  $pieces[$cursor] = substr($data, $cursor - $offset, $start - $cursor);
     50                     }
+    51    45x              $cursor = $start + \strlen($this->segments[$start]);
     52                 }
+    53   651x          if ($cursor < $end) {
+    54   651x              $pieces[$cursor] = substr($data, $cursor - $offset);
     55                 }
     56
+    57   651x          foreach ($pieces as $start => $piece) {
+    58   651x              $this->insert($start, $piece);
     59                 }
     60             }
     61
+    62   644x      public function read(): string
     63             {
+    64   644x          $out = '';
+    65   644x          $taken = 0;
+    66   644x          foreach ($this->starts as $start) {
+    67   636x              if ($start !== $this->readOffset) {
+    68    55x                  break;
     69                     }
+    70   630x              $segment = $this->segments[$start];
+    71   630x              unset($this->segments[$start]);
+    72   630x              $out .= $segment;
+    73   630x              $this->readOffset += \strlen($segment);
+    74   630x              ++$taken;
     75                 }
+    76   644x          array_splice($this->starts, 0, $taken);
+    77   644x          $this->buffered -= \strlen($out);
     78
+    79   644x          return $out;
     80             }
     81
+    82   601x      public function readOffset(): int
     83             {
+    84   601x          return $this->readOffset;
     85             }
     86
+    87    79x      public function buffered(): int
     88             {
+    89    79x          return $this->buffered;
     90             }
     91
+    92   651x      private function insert(int $start, string $piece): void
     93             {
+    94   651x          $index = $this->firstEndingAfter($start);
+    95   651x          $previous = $index - 1;
     96
+    97   651x          if ($previous >= 0 && $this->starts[$previous] + \strlen($this->segments[$this->starts[$previous]]) === $start) {
+    98   126x              $this->segments[$this->starts[$previous]] .= $piece;
     99                 } else {
+   100   651x              if (\count($this->starts) >= self::MAX_SEGMENTS) {
+   101     5x                  throw new ProtocolError($this->code, \sprintf('The peer sent more than %d separate out-of-order fragments. Send data in order or fill gaps before sending further ahead.', self::MAX_SEGMENTS));
    102                     }
+   103   651x              array_splice($this->starts, $index, 0, [$start]);
+   104   651x              $this->segments[$start] = $piece;
    105                 }
    106
+   107   651x          $this->buffered += \strlen($piece);
    108             }
    109
+   110   651x      private function firstEndingAfter(int $offset): int
    111             {
+   112   651x          $low = 0;
+   113   651x          $high = \count($this->starts);
+   114   651x          while ($low < $high) {
+   115   141x              $mid = ($low + $high) >> 1;
+   116   141x              $start = $this->starts[$mid];
+   117   141x              if ($start + \strlen($this->segments[$start]) > $offset) {
+   118    59x                  $high = $mid;
    119                     } else {
+   120   131x                  $low = $mid + 1;
    121                     }
    122                 }
    123
+   124   651x          return $low;
    125             }
    126         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
