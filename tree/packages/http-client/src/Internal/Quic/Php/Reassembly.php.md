[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Reassembly.php`

# `packages/http-client/src/Internal/Quic/Php/Reassembly.php`

**100.0%** of lines covered: 54 of 54.

[View on GitHub](https://github.com/psr-components/psr-components/blob/999cced9e4574403523e93006c90cf758bb79ce6/packages/http-client/src/Internal/Quic/Php/Reassembly.php) at `999cced`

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
+    24   236x      public function __construct(private readonly int $limit, private readonly TransportError $code) {}
     25
+    26   211x      public function add(int $offset, string $data): void
     27             {
+    28   211x          $end = $offset + \strlen($data);
     29
+    30   211x          if ($end > $this->readOffset + $this->limit) {
+    31     5x              throw new ProtocolError($this->code, \sprintf('Received data up to offset %d, beyond the %d-byte limit past offset %d. Stop sending beyond the advertised window.', $end, $this->limit, $this->readOffset));
     32                 }
     33
+    34   210x          if ($offset < $this->readOffset) {
+    35    41x              $data = substr($data, $this->readOffset - $offset);
+    36    41x              $offset = $this->readOffset;
     37                 }
     38
+    39   210x          if ('' === $data) {
+    40    41x              return;
     41                 }
     42
+    43   210x          $cursor = $offset;
+    44   210x          $pieces = [];
+    45   210x          $count = \count($this->starts);
+    46   210x          for ($k = $this->firstEndingAfter($offset); $k < $count && $this->starts[$k] < $end; ++$k) {
+    47    38x              $start = $this->starts[$k];
+    48    38x              if ($start > $cursor) {
+    49    32x                  $pieces[$cursor] = substr($data, $cursor - $offset, $start - $cursor);
     50                     }
+    51    38x              $cursor = $start + \strlen($this->segments[$start]);
     52                 }
+    53   210x          if ($cursor < $end) {
+    54   210x              $pieces[$cursor] = substr($data, $cursor - $offset);
     55                 }
     56
+    57   210x          foreach ($pieces as $start => $piece) {
+    58   210x              $this->insert($start, $piece);
     59                 }
     60             }
     61
+    62   195x      public function read(): string
     63             {
+    64   195x          $out = '';
+    65   195x          $taken = 0;
+    66   195x          foreach ($this->starts as $start) {
+    67   195x              if ($start !== $this->readOffset) {
+    68    38x                  break;
     69                     }
+    70   194x              $segment = $this->segments[$start];
+    71   194x              unset($this->segments[$start]);
+    72   194x              $out .= $segment;
+    73   194x              $this->readOffset += \strlen($segment);
+    74   194x              ++$taken;
     75                 }
+    76   195x          array_splice($this->starts, 0, $taken);
+    77   195x          $this->buffered -= \strlen($out);
     78
+    79   195x          return $out;
     80             }
     81
+    82    78x      public function readOffset(): int
     83             {
+    84    78x          return $this->readOffset;
     85             }
     86
+    87    35x      public function buffered(): int
     88             {
+    89    35x          return $this->buffered;
     90             }
     91
+    92   210x      private function insert(int $start, string $piece): void
     93             {
+    94   210x          $index = $this->firstEndingAfter($start);
+    95   210x          $previous = $index - 1;
     96
+    97   210x          if ($previous >= 0 && $this->starts[$previous] + \strlen($this->segments[$this->starts[$previous]]) === $start) {
+    98    62x              $this->segments[$this->starts[$previous]] .= $piece;
     99                 } else {
+   100   210x              if (\count($this->starts) >= self::MAX_SEGMENTS) {
+   101     5x                  throw new ProtocolError($this->code, \sprintf('The peer sent more than %d separate out-of-order fragments. Send data in order or fill gaps before sending further ahead.', self::MAX_SEGMENTS));
    102                     }
+   103   210x              array_splice($this->starts, $index, 0, [$start]);
+   104   210x              $this->segments[$start] = $piece;
    105                 }
    106
+   107   210x          $this->buffered += \strlen($piece);
    108             }
    109
+   110   210x      private function firstEndingAfter(int $offset): int
    111             {
+   112   210x          $low = 0;
+   113   210x          $high = \count($this->starts);
+   114   210x          while ($low < $high) {
+   115    68x              $mid = ($low + $high) >> 1;
+   116    68x              $start = $this->starts[$mid];
+   117    68x              if ($start + \strlen($this->segments[$start]) > $offset) {
+   118    45x                  $high = $mid;
    119                     } else {
+   120    63x                  $low = $mid + 1;
    121                     }
    122                 }
    123
+   124   210x          return $low;
    125             }
    126         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
