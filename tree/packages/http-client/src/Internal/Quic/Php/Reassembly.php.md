[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Reassembly.php`

# `packages/http-client/src/Internal/Quic/Php/Reassembly.php`

**100.0%** of lines covered: 54 of 54.

[View on GitHub](https://github.com/psr-components/psr-components/blob/76e303ad3c690744d43aa118b004a7f7ef60522a/packages/http-client/src/Internal/Quic/Php/Reassembly.php) at `76e303a`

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
+    24   578x      public function __construct(private readonly int $limit, private readonly TransportError $code) {}
     25
+    26   532x      public function add(int $offset, string $data): void
     27             {
+    28   532x          $end = $offset + \strlen($data);
     29
+    30   532x          if ($end > $this->readOffset + $this->limit) {
+    31     5x              throw new ProtocolError($this->code, \sprintf('Received data up to offset %d, beyond the %d-byte limit past offset %d. Stop sending beyond the advertised window.', $end, $this->limit, $this->readOffset));
     32                 }
     33
+    34   531x          if ($offset < $this->readOffset) {
+    35    51x              $data = substr($data, $this->readOffset - $offset);
+    36    51x              $offset = $this->readOffset;
     37                 }
     38
+    39   531x          if ('' === $data) {
+    40    52x              return;
     41                 }
     42
+    43   531x          $cursor = $offset;
+    44   531x          $pieces = [];
+    45   531x          $count = \count($this->starts);
+    46   531x          for ($k = $this->firstEndingAfter($offset); $k < $count && $this->starts[$k] < $end; ++$k) {
+    47    41x              $start = $this->starts[$k];
+    48    41x              if ($start > $cursor) {
+    49    32x                  $pieces[$cursor] = substr($data, $cursor - $offset, $start - $cursor);
     50                     }
+    51    41x              $cursor = $start + \strlen($this->segments[$start]);
     52                 }
+    53   531x          if ($cursor < $end) {
+    54   531x              $pieces[$cursor] = substr($data, $cursor - $offset);
     55                 }
     56
+    57   531x          foreach ($pieces as $start => $piece) {
+    58   531x              $this->insert($start, $piece);
     59                 }
     60             }
     61
+    62   516x      public function read(): string
     63             {
+    64   516x          $out = '';
+    65   516x          $taken = 0;
+    66   516x          foreach ($this->starts as $start) {
+    67   516x              if ($start !== $this->readOffset) {
+    68    43x                  break;
     69                     }
+    70   515x              $segment = $this->segments[$start];
+    71   515x              unset($this->segments[$start]);
+    72   515x              $out .= $segment;
+    73   515x              $this->readOffset += \strlen($segment);
+    74   515x              ++$taken;
     75                 }
+    76   516x          array_splice($this->starts, 0, $taken);
+    77   516x          $this->buffered -= \strlen($out);
     78
+    79   516x          return $out;
     80             }
     81
+    82   478x      public function readOffset(): int
     83             {
+    84   478x          return $this->readOffset;
     85             }
     86
+    87    35x      public function buffered(): int
     88             {
+    89    35x          return $this->buffered;
     90             }
     91
+    92   531x      private function insert(int $start, string $piece): void
     93             {
+    94   531x          $index = $this->firstEndingAfter($start);
+    95   531x          $previous = $index - 1;
     96
+    97   531x          if ($previous >= 0 && $this->starts[$previous] + \strlen($this->segments[$this->starts[$previous]]) === $start) {
+    98   108x              $this->segments[$this->starts[$previous]] .= $piece;
     99                 } else {
+   100   531x              if (\count($this->starts) >= self::MAX_SEGMENTS) {
+   101     5x                  throw new ProtocolError($this->code, \sprintf('The peer sent more than %d separate out-of-order fragments. Send data in order or fill gaps before sending further ahead.', self::MAX_SEGMENTS));
    102                     }
+   103   531x              array_splice($this->starts, $index, 0, [$start]);
+   104   531x              $this->segments[$start] = $piece;
    105                 }
    106
+   107   531x          $this->buffered += \strlen($piece);
    108             }
    109
+   110   531x      private function firstEndingAfter(int $offset): int
    111             {
+   112   531x          $low = 0;
+   113   531x          $high = \count($this->starts);
+   114   531x          while ($low < $high) {
+   115   117x              $mid = ($low + $high) >> 1;
+   116   117x              $start = $this->starts[$mid];
+   117   117x              if ($start + \strlen($this->segments[$start]) > $offset) {
+   118    53x                  $high = $mid;
    119                     } else {
+   120   109x                  $low = $mid + 1;
    121                     }
    122                 }
    123
+   124   531x          return $low;
    125             }
    126         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
