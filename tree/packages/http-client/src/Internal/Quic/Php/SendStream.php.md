[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `SendStream.php`

# `packages/http-client/src/Internal/Quic/Php/SendStream.php`

**100.0%** of lines covered: 106 of 106.

[View on GitHub](https://github.com/psr-components/psr-components/blob/63462f3430b145637ef487b8636771a83232d3c6/packages/http-client/src/Internal/Quic/Php/SendStream.php) at `63462f3`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-23 | no change | 100.0% | [#62 fix\(http-client\): tighten QUIC stream resets, probes and ACKs, and the TLS suite list](https://github.com/psr-components/psr-components/pull/62) |
| 2026-12-22 | no change | 100.0% | [#59 feat: run the PHP QUIC client in the QUIC Interop Runner](https://github.com/psr-components/psr-components/pull/59) |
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
      7         use LogicException;
      8         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
      9         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
     10         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamDataBlocked;
     11
     12         /**
     13          * @internal
     14          */
     15         final class SendStream
     16         {
     17             private readonly FlowCredit $credit;
     18
     19             private string $buffer = '';
     20
     21             private int $base = 0;
     22
     23             private int $written = 0;
     24
     25             private int $sent = 0;
     26
     27             private int $acked = 0;
     28
     29             /** @var list<array{int, int}> */
     30             private array $ackedAbove = [];
     31
     32             /** @var list<array{int, int}> */
     33             private array $lost = [];
     34
     35             private ?int $finalSize = null;
     36
     37             private bool $finSent = false;
     38
     39             private bool $finLost = false;
     40
     41             private bool $finAcked = false;
     42
     43             private ?ResetStream $reset = null;
     44
     45             private bool $resetAcked = false;
     46
+    47   585x      public function __construct(public readonly int $id, int $maxStreamData, private readonly FlowCredit $connection)
     48             {
+    49   585x          $this->credit = new FlowCredit($maxStreamData);
     50             }
     51
+    52   570x      public function write(string $bytes, bool $fin): int
     53             {
+    54   570x          if ($this->reset instanceof ResetStream) {
+    55     3x              return 0;
     56                 }
     57
+    58   570x          if (null !== $this->finalSize) {
+    59     2x              throw new LogicException(\sprintf('Stream %d is already finished; write to a new stream.', $this->id));
     60                 }
     61
+    62   570x          $length = \strlen($bytes);
+    63   570x          $accepted = min($this->credit->want($length), $this->connection->want($length));
+    64   570x          $this->credit->consume($accepted);
+    65   570x          $this->connection->consume($accepted);
+    66   570x          $this->buffer .= $accepted === $length ? $bytes : substr($bytes, 0, $accepted);
+    67   570x          $this->written += $accepted;
     68
+    69   570x          if ($fin && $accepted === $length) {
+    70   333x              $this->finalSize = $this->written;
     71                 }
     72
+    73   570x          return $accepted;
     74             }
     75
+    76   556x      public function next(int $maxBytes): ?Stream
     77             {
+    78   556x          if ($this->reset instanceof ResetStream) {
+    79    15x              return null;
     80                 }
     81
+    82   556x          if ([] !== $this->lost && $maxBytes > 0) {
+    83    79x              [$start, $end] = $this->lost[0];
+    84    79x              $length = min($end - $start, $maxBytes);
     85
+    86    79x              if ($start + $length === $end) {
+    87    79x                  array_shift($this->lost);
     88                     } else {
+    89    14x                  $this->lost[0] = [$start + $length, $end];
     90                     }
     91
+    92    79x              return $this->frame($start, $length);
     93                 }
     94
+    95   556x          $length = min($this->written - $this->sent, $maxBytes);
     96
+    97   556x          if (0 === $length && ($this->finalSize !== $this->sent || ($this->finSent && !$this->finLost))) {
+    98   552x              return null;
     99                 }
    100
+   101   556x          $start = $this->sent;
+   102   556x          $this->sent += $length;
    103
+   104   556x          return $this->frame($start, $length);
    105             }
    106
+   107   511x      public function acked(int $offset, int $length, bool $fin): void
    108             {
+   109   511x          if ($this->reset instanceof ResetStream) {
+   110    21x              return;
    111                 }
    112
+   113   510x          $end = $offset + $length;
+   114   510x          $this->lost = self::subtract($this->lost, $offset, $end);
    115
+   116   510x          if ($fin) {
+   117   314x              $this->finAcked = true;
+   118   314x              $this->finLost = false;
    119                 }
    120
+   121   510x          $start = max($offset, $this->acked);
    122
+   123   510x          if ($start >= $end) {
+   124    26x              return;
    125                 }
    126
+   127   510x          $this->ackedAbove = self::merge($this->ackedAbove, $start, $end);
    128
+   129   510x          if ($this->ackedAbove[0][0] === $this->acked) {
+   130   510x              $this->acked = $this->ackedAbove[0][1];
+   131   510x              array_shift($this->ackedAbove);
    132                 }
    133
+   134   510x          if (2 * ($this->acked - $this->base) >= \strlen($this->buffer)) {
+   135   509x              $this->buffer = substr($this->buffer, $this->acked - $this->base);
+   136   509x              $this->base = $this->acked;
    137                 }
    138             }
    139
+   140   102x      public function lost(int $offset, int $length, bool $fin): bool
    141             {
+   142   102x          if ($this->reset instanceof ResetStream) {
+   143     1x              return false;
    144                 }
    145
+   146   102x          if ($fin && !$this->finAcked) {
+   147    21x              $this->finLost = true;
    148                 }
    149
+   150   102x          $start = max($offset, $this->acked);
+   151   102x          $pieces = $start < $offset + $length ? [[$start, $offset + $length]] : [];
    152
+   153   102x          foreach ($this->ackedAbove as [$ackedStart, $ackedEnd]) {
+   154    11x              $pieces = self::subtract($pieces, $ackedStart, $ackedEnd);
    155                 }
    156
+   157   102x          foreach ($pieces as [$pieceStart, $pieceEnd]) {
+   158    82x              $this->lost = self::merge($this->lost, $pieceStart, $pieceEnd);
    159                 }
    160
+   161   102x          return $pieces !== [];
    162             }
    163
+   164    66x      public function reset(int $code): ?ResetStream
    165             {
+   166    66x          if (!$this->reset instanceof ResetStream) {
+   167    66x              if ($this->done()) {
+   168    28x                  return null;
    169                     }
    170
+   171    38x              $this->reset = new ResetStream($this->id, $code, $this->written);
+   172    38x              $this->buffer = '';
+   173    38x              $this->lost = [];
+   174    38x              $this->ackedAbove = [];
    175                 }
    176
+   177    38x          return $this->reset;
    178             }
    179
+   180    26x      public function stopped(int $code): ?ResetStream
    181             {
+   182    26x          return $this->reset instanceof ResetStream ? null : $this->reset($code);
    183             }
    184
+   185     4x      public function lostReset(): ?ResetStream
    186             {
+   187     4x          return $this->resetAcked ? null : $this->reset;
    188             }
    189
+   190    26x      public function resetAcknowledged(): void
    191             {
+   192    26x          $this->resetAcked = $this->reset instanceof ResetStream;
    193             }
    194
+   195    18x      public function writable(): int
    196             {
+   197    18x          if ($this->reset instanceof ResetStream || null !== $this->finalSize) {
+   198     1x              return 0;
    199                 }
    200
+   201    17x          return min($this->credit->available(), $this->connection->available());
    202             }
    203
+   204    31x      public function credit(int $maxStreamData): void
    205             {
+   206    31x          $this->credit->raise($maxStreamData);
    207             }
    208
+   209   384x      public function blocked(): ?StreamDataBlocked
    210             {
+   211   384x          $limit = $this->reset instanceof ResetStream ? null : $this->credit->blocked();
    212
+   213   384x          return null === $limit ? null : new StreamDataBlocked($this->id, $limit);
    214             }
    215
+   216   392x      public function done(): bool
    217             {
+   218   392x          return $this->reset instanceof ResetStream ? $this->resetAcked : $this->finAcked && $this->acked === $this->finalSize;
    219             }
    220
+   221    18x      public function buffered(): int
    222             {
+   223    18x          return \strlen($this->buffer);
    224             }
    225
+   226   556x      private function frame(int $start, int $length): Stream
    227             {
+   228   556x          $fin = $this->finalSize === $start + $length;
    229
+   230   556x          if ($fin) {
+   231   331x              $this->finSent = true;
+   232   331x              $this->finLost = false;
    233                 }
    234
+   235   556x          return new Stream($this->id, $start, substr($this->buffer, $start - $this->base, $length), $fin);
    236             }
    237
    238             /**
    239              * @param list<array{int, int}> $ranges
    240              *
    241              * @return list<array{int, int}>
    242              */
+   243   516x      private static function merge(array $ranges, int $start, int $end): array
    244             {
+   245   516x          $merged = [];
+   246   516x          $placed = false;
    247
+   248   516x          foreach ($ranges as [$rangeStart, $rangeEnd]) {
+   249    44x              if ($rangeEnd < $start) {
+   250    11x                  $merged[] = [$rangeStart, $rangeEnd];
+   251    44x              } elseif ($rangeStart > $end) {
+   252    12x                  if (!$placed) {
+   253    12x                      $merged[] = [$start, $end];
+   254    12x                      $placed = true;
    255                         }
+   256    12x                  $merged[] = [$rangeStart, $rangeEnd];
    257                     } else {
+   258    43x                  $start = min($start, $rangeStart);
+   259    43x                  $end = max($end, $rangeEnd);
    260                     }
    261                 }
    262
+   263   516x          if (!$placed) {
+   264   516x              $merged[] = [$start, $end];
    265                 }
    266
+   267   516x          return $merged;
    268             }
    269
    270             /**
    271              * @param list<array{int, int}> $ranges
    272              *
    273              * @return list<array{int, int}>
    274              */
+   275   510x      private static function subtract(array $ranges, int $start, int $end): array
    276             {
+   277   510x          $kept = [];
    278
+   279   510x          foreach ($ranges as [$rangeStart, $rangeEnd]) {
+   280    13x              if ($rangeEnd <= $start || $rangeStart >= $end) {
+   281    12x                  $kept[] = [$rangeStart, $rangeEnd];
    282
+   283    12x                  continue;
    284                     }
    285
+   286     5x              if ($rangeStart < $start) {
+   287     1x                  $kept[] = [$rangeStart, $start];
    288                     }
    289
+   290     5x              if ($rangeEnd > $end) {
+   291     2x                  $kept[] = [$end, $rangeEnd];
    292                     }
    293                 }
    294
+   295   510x          return $kept;
    296             }
    297         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
