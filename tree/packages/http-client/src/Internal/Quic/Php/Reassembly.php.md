[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Reassembly.php`

# `packages/http-client/src/Internal/Quic/Php/Reassembly.php`

**100.0%** of lines covered: 54 of 54.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4a5ccf33526c5fcd42569773039d4b91c673ebe/packages/http-client/src/Internal/Quic/Php/Reassembly.php) at `b4a5ccf`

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
+    24   565x      public function __construct(private readonly int $limit, private readonly TransportError $code) {}
     25
+    26   519x      public function add(int $offset, string $data): void
     27             {
+    28   519x          $end = $offset + \strlen($data);
     29
+    30   519x          if ($end > $this->readOffset + $this->limit) {
+    31     5x              throw new ProtocolError($this->code, \sprintf('Received data up to offset %d, beyond the %d-byte limit past offset %d. Stop sending beyond the advertised window.', $end, $this->limit, $this->readOffset));
     32                 }
     33
+    34   518x          if ($offset < $this->readOffset) {
+    35    51x              $data = substr($data, $this->readOffset - $offset);
+    36    51x              $offset = $this->readOffset;
     37                 }
     38
+    39   518x          if ('' === $data) {
+    40    52x              return;
     41                 }
     42
+    43   518x          $cursor = $offset;
+    44   518x          $pieces = [];
+    45   518x          $count = \count($this->starts);
+    46   518x          for ($k = $this->firstEndingAfter($offset); $k < $count && $this->starts[$k] < $end; ++$k) {
+    47    41x              $start = $this->starts[$k];
+    48    41x              if ($start > $cursor) {
+    49    32x                  $pieces[$cursor] = substr($data, $cursor - $offset, $start - $cursor);
     50                     }
+    51    41x              $cursor = $start + \strlen($this->segments[$start]);
     52                 }
+    53   518x          if ($cursor < $end) {
+    54   518x              $pieces[$cursor] = substr($data, $cursor - $offset);
     55                 }
     56
+    57   518x          foreach ($pieces as $start => $piece) {
+    58   518x              $this->insert($start, $piece);
     59                 }
     60             }
     61
+    62   503x      public function read(): string
     63             {
+    64   503x          $out = '';
+    65   503x          $taken = 0;
+    66   503x          foreach ($this->starts as $start) {
+    67   503x              if ($start !== $this->readOffset) {
+    68    39x                  break;
     69                     }
+    70   502x              $segment = $this->segments[$start];
+    71   502x              unset($this->segments[$start]);
+    72   502x              $out .= $segment;
+    73   502x              $this->readOffset += \strlen($segment);
+    74   502x              ++$taken;
     75                 }
+    76   503x          array_splice($this->starts, 0, $taken);
+    77   503x          $this->buffered -= \strlen($out);
     78
+    79   503x          return $out;
     80             }
     81
+    82   465x      public function readOffset(): int
     83             {
+    84   465x          return $this->readOffset;
     85             }
     86
+    87    35x      public function buffered(): int
     88             {
+    89    35x          return $this->buffered;
     90             }
     91
+    92   518x      private function insert(int $start, string $piece): void
     93             {
+    94   518x          $index = $this->firstEndingAfter($start);
+    95   518x          $previous = $index - 1;
     96
+    97   518x          if ($previous >= 0 && $this->starts[$previous] + \strlen($this->segments[$this->starts[$previous]]) === $start) {
+    98    98x              $this->segments[$this->starts[$previous]] .= $piece;
     99                 } else {
+   100   518x              if (\count($this->starts) >= self::MAX_SEGMENTS) {
+   101     5x                  throw new ProtocolError($this->code, \sprintf('The peer sent more than %d separate out-of-order fragments. Send data in order or fill gaps before sending further ahead.', self::MAX_SEGMENTS));
    102                     }
+   103   518x              array_splice($this->starts, $index, 0, [$start]);
+   104   518x              $this->segments[$start] = $piece;
    105                 }
    106
+   107   518x          $this->buffered += \strlen($piece);
    108             }
    109
+   110   518x      private function firstEndingAfter(int $offset): int
    111             {
+   112   518x          $low = 0;
+   113   518x          $high = \count($this->starts);
+   114   518x          while ($low < $high) {
+   115   107x              $mid = ($low + $high) >> 1;
+   116   107x              $start = $this->starts[$mid];
+   117   107x              if ($start + \strlen($this->segments[$start]) > $offset) {
+   118    49x                  $high = $mid;
    119                     } else {
+   120    99x                  $low = $mid + 1;
    121                     }
    122                 }
    123
+   124   518x          return $low;
    125             }
    126         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
