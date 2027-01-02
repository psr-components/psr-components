[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Reassembly.php`

# `packages/http-client/src/Internal/Quic/Php/Reassembly.php`

**100.0%** of lines covered: 54 of 54.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/http-client/src/Internal/Quic/Php/Reassembly.php) at `b4c370c`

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
+    24   771x      public function __construct(private readonly int $limit, private readonly TransportError $code) {}
     25
+    26   679x      public function add(int $offset, string $data): void
     27             {
+    28   679x          $end = $offset + \strlen($data);
     29
+    30   679x          if ($end > $this->readOffset + $this->limit) {
+    31     5x              throw new ProtocolError($this->code, \sprintf('Received data up to offset %d, beyond the %d-byte limit past offset %d. Stop sending beyond the advertised window.', $end, $this->limit, $this->readOffset));
     32                 }
     33
+    34   678x          if ($offset < $this->readOffset) {
+    35    65x              $data = substr($data, $this->readOffset - $offset);
+    36    65x              $offset = $this->readOffset;
     37                 }
     38
+    39   678x          if ('' === $data) {
+    40    66x              return;
     41                 }
     42
+    43   678x          $cursor = $offset;
+    44   678x          $pieces = [];
+    45   678x          $count = \count($this->starts);
+    46   678x          for ($k = $this->firstEndingAfter($offset); $k < $count && $this->starts[$k] < $end; ++$k) {
+    47    43x              $start = $this->starts[$k];
+    48    43x              if ($start > $cursor) {
+    49    35x                  $pieces[$cursor] = substr($data, $cursor - $offset, $start - $cursor);
     50                     }
+    51    43x              $cursor = $start + \strlen($this->segments[$start]);
     52                 }
+    53   678x          if ($cursor < $end) {
+    54   678x              $pieces[$cursor] = substr($data, $cursor - $offset);
     55                 }
     56
+    57   678x          foreach ($pieces as $start => $piece) {
+    58   678x              $this->insert($start, $piece);
     59                 }
     60             }
     61
+    62   671x      public function read(): string
     63             {
+    64   671x          $out = '';
+    65   671x          $taken = 0;
+    66   671x          foreach ($this->starts as $start) {
+    67   663x              if ($start !== $this->readOffset) {
+    68    66x                  break;
     69                     }
+    70   657x              $segment = $this->segments[$start];
+    71   657x              unset($this->segments[$start]);
+    72   657x              $out .= $segment;
+    73   657x              $this->readOffset += \strlen($segment);
+    74   657x              ++$taken;
     75                 }
+    76   671x          array_splice($this->starts, 0, $taken);
+    77   671x          $this->buffered -= \strlen($out);
     78
+    79   671x          return $out;
     80             }
     81
+    82   624x      public function readOffset(): int
     83             {
+    84   624x          return $this->readOffset;
     85             }
     86
+    87    79x      public function buffered(): int
     88             {
+    89    79x          return $this->buffered;
     90             }
     91
+    92   678x      private function insert(int $start, string $piece): void
     93             {
+    94   678x          $index = $this->firstEndingAfter($start);
+    95   678x          $previous = $index - 1;
     96
+    97   678x          if ($previous >= 0 && $this->starts[$previous] + \strlen($this->segments[$this->starts[$previous]]) === $start) {
+    98   130x              $this->segments[$this->starts[$previous]] .= $piece;
     99                 } else {
+   100   678x              if (\count($this->starts) >= self::MAX_SEGMENTS) {
+   101     5x                  throw new ProtocolError($this->code, \sprintf('The peer sent more than %d separate out-of-order fragments. Send data in order or fill gaps before sending further ahead.', self::MAX_SEGMENTS));
    102                     }
+   103   678x              array_splice($this->starts, $index, 0, [$start]);
+   104   678x              $this->segments[$start] = $piece;
    105                 }
    106
+   107   678x          $this->buffered += \strlen($piece);
    108             }
    109
+   110   678x      private function firstEndingAfter(int $offset): int
    111             {
+   112   678x          $low = 0;
+   113   678x          $high = \count($this->starts);
+   114   678x          while ($low < $high) {
+   115   143x              $mid = ($low + $high) >> 1;
+   116   143x              $start = $this->starts[$mid];
+   117   143x              if ($start + \strlen($this->segments[$start]) > $offset) {
+   118    69x                  $high = $mid;
    119                     } else {
+   120   135x                  $low = $mid + 1;
    121                     }
    122                 }
    123
+   124   678x          return $low;
    125             }
    126         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
