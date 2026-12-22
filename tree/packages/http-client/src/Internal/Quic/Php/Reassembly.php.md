[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Reassembly.php`

# `packages/http-client/src/Internal/Quic/Php/Reassembly.php`

**100.0%** of lines covered: 54 of 54.

[View on GitHub](https://github.com/psr-components/psr-components/blob/41f66074262d33cb4528052ed64af98d2387a96e/packages/http-client/src/Internal/Quic/Php/Reassembly.php) at `41f6607`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    24   534x      public function __construct(private readonly int $limit, private readonly TransportError $code) {}
     25
+    26   488x      public function add(int $offset, string $data): void
     27             {
+    28   488x          $end = $offset + \strlen($data);
     29
+    30   488x          if ($end > $this->readOffset + $this->limit) {
+    31     5x              throw new ProtocolError($this->code, \sprintf('Received data up to offset %d, beyond the %d-byte limit past offset %d. Stop sending beyond the advertised window.', $end, $this->limit, $this->readOffset));
     32                 }
     33
+    34   487x          if ($offset < $this->readOffset) {
+    35    43x              $data = substr($data, $this->readOffset - $offset);
+    36    43x              $offset = $this->readOffset;
     37                 }
     38
+    39   487x          if ('' === $data) {
+    40    44x              return;
     41                 }
     42
+    43   487x          $cursor = $offset;
+    44   487x          $pieces = [];
+    45   487x          $count = \count($this->starts);
+    46   487x          for ($k = $this->firstEndingAfter($offset); $k < $count && $this->starts[$k] < $end; ++$k) {
+    47    39x              $start = $this->starts[$k];
+    48    39x              if ($start > $cursor) {
+    49    32x                  $pieces[$cursor] = substr($data, $cursor - $offset, $start - $cursor);
     50                     }
+    51    39x              $cursor = $start + \strlen($this->segments[$start]);
     52                 }
+    53   487x          if ($cursor < $end) {
+    54   487x              $pieces[$cursor] = substr($data, $cursor - $offset);
     55                 }
     56
+    57   487x          foreach ($pieces as $start => $piece) {
+    58   487x              $this->insert($start, $piece);
     59                 }
     60             }
     61
+    62   472x      public function read(): string
     63             {
+    64   472x          $out = '';
+    65   472x          $taken = 0;
+    66   472x          foreach ($this->starts as $start) {
+    67   472x              if ($start !== $this->readOffset) {
+    68    38x                  break;
     69                     }
+    70   471x              $segment = $this->segments[$start];
+    71   471x              unset($this->segments[$start]);
+    72   471x              $out .= $segment;
+    73   471x              $this->readOffset += \strlen($segment);
+    74   471x              ++$taken;
     75                 }
+    76   472x          array_splice($this->starts, 0, $taken);
+    77   472x          $this->buffered -= \strlen($out);
     78
+    79   472x          return $out;
     80             }
     81
+    82   326x      public function readOffset(): int
     83             {
+    84   326x          return $this->readOffset;
     85             }
     86
+    87    35x      public function buffered(): int
     88             {
+    89    35x          return $this->buffered;
     90             }
     91
+    92   487x      private function insert(int $start, string $piece): void
     93             {
+    94   487x          $index = $this->firstEndingAfter($start);
+    95   487x          $previous = $index - 1;
     96
+    97   487x          if ($previous >= 0 && $this->starts[$previous] + \strlen($this->segments[$this->starts[$previous]]) === $start) {
+    98    87x              $this->segments[$this->starts[$previous]] .= $piece;
     99                 } else {
+   100   487x              if (\count($this->starts) >= self::MAX_SEGMENTS) {
+   101     5x                  throw new ProtocolError($this->code, \sprintf('The peer sent more than %d separate out-of-order fragments. Send data in order or fill gaps before sending further ahead.', self::MAX_SEGMENTS));
    102                     }
+   103   487x              array_splice($this->starts, $index, 0, [$start]);
+   104   487x              $this->segments[$start] = $piece;
    105                 }
    106
+   107   487x          $this->buffered += \strlen($piece);
    108             }
    109
+   110   487x      private function firstEndingAfter(int $offset): int
    111             {
+   112   487x          $low = 0;
+   113   487x          $high = \count($this->starts);
+   114   487x          while ($low < $high) {
+   115    94x              $mid = ($low + $high) >> 1;
+   116    94x              $start = $this->starts[$mid];
+   117    94x              if ($start + \strlen($this->segments[$start]) > $offset) {
+   118    46x                  $high = $mid;
    119                     } else {
+   120    88x                  $low = $mid + 1;
    121                     }
    122                 }
    123
+   124   487x          return $low;
    125             }
    126         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
