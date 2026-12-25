[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `SendStream.php`

# `packages/http-client/src/Internal/Quic/Php/SendStream.php`

**100.0%** of lines covered: 106 of 106.

[View on GitHub](https://github.com/psr-components/psr-components/blob/18f113a262f346c5826550808bfa2ea3af904fd9/packages/http-client/src/Internal/Quic/Php/SendStream.php) at `18f113a`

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
+    47   590x      public function __construct(public readonly int $id, int $maxStreamData, private readonly FlowCredit $connection)
     48             {
+    49   590x          $this->credit = new FlowCredit($maxStreamData);
     50             }
     51
+    52   575x      public function write(string $bytes, bool $fin): int
     53             {
+    54   575x          if ($this->reset instanceof ResetStream) {
+    55     3x              return 0;
     56                 }
     57
+    58   575x          if (null !== $this->finalSize) {
+    59     2x              throw new LogicException(\sprintf('Stream %d is already finished; write to a new stream.', $this->id));
     60                 }
     61
+    62   575x          $length = \strlen($bytes);
+    63   575x          $accepted = min($this->credit->want($length), $this->connection->want($length));
+    64   575x          $this->credit->consume($accepted);
+    65   575x          $this->connection->consume($accepted);
+    66   575x          $this->buffer .= $accepted === $length ? $bytes : substr($bytes, 0, $accepted);
+    67   575x          $this->written += $accepted;
     68
+    69   575x          if ($fin && $accepted === $length) {
+    70   333x              $this->finalSize = $this->written;
     71                 }
     72
+    73   575x          return $accepted;
     74             }
     75
+    76   561x      public function next(int $maxBytes): ?Stream
     77             {
+    78   561x          if ($this->reset instanceof ResetStream) {
+    79    15x              return null;
     80                 }
     81
+    82   561x          if ([] !== $this->lost && $maxBytes > 0) {
+    83    83x              [$start, $end] = $this->lost[0];
+    84    83x              $length = min($end - $start, $maxBytes);
     85
+    86    83x              if ($start + $length === $end) {
+    87    83x                  array_shift($this->lost);
     88                     } else {
+    89    14x                  $this->lost[0] = [$start + $length, $end];
     90                     }
     91
+    92    83x              return $this->frame($start, $length);
     93                 }
     94
+    95   561x          $length = min($this->written - $this->sent, $maxBytes);
     96
+    97   561x          if (0 === $length && ($this->finalSize !== $this->sent || ($this->finSent && !$this->finLost))) {
+    98   557x              return null;
     99                 }
    100
+   101   561x          $start = $this->sent;
+   102   561x          $this->sent += $length;
    103
+   104   561x          return $this->frame($start, $length);
    105             }
    106
+   107   514x      public function acked(int $offset, int $length, bool $fin): void
    108             {
+   109   514x          if ($this->reset instanceof ResetStream) {
+   110    17x              return;
    111                 }
    112
+   113   513x          $end = $offset + $length;
+   114   513x          $this->lost = self::subtract($this->lost, $offset, $end);
    115
+   116   513x          if ($fin) {
+   117   314x              $this->finAcked = true;
+   118   314x              $this->finLost = false;
    119                 }
    120
+   121   513x          $start = max($offset, $this->acked);
    122
+   123   513x          if ($start >= $end) {
+   124    26x              return;
    125                 }
    126
+   127   513x          $this->ackedAbove = self::merge($this->ackedAbove, $start, $end);
    128
+   129   513x          if ($this->ackedAbove[0][0] === $this->acked) {
+   130   513x              $this->acked = $this->ackedAbove[0][1];
+   131   513x              array_shift($this->ackedAbove);
    132                 }
    133
+   134   513x          if (2 * ($this->acked - $this->base) >= \strlen($this->buffer)) {
+   135   512x              $this->buffer = substr($this->buffer, $this->acked - $this->base);
+   136   512x              $this->base = $this->acked;
    137                 }
    138             }
    139
+   140   101x      public function lost(int $offset, int $length, bool $fin): bool
    141             {
+   142   101x          if ($this->reset instanceof ResetStream) {
+   143     1x              return false;
    144                 }
    145
+   146   101x          if ($fin && !$this->finAcked) {
+   147    22x              $this->finLost = true;
    148                 }
    149
+   150   101x          $start = max($offset, $this->acked);
+   151   101x          $pieces = $start < $offset + $length ? [[$start, $offset + $length]] : [];
    152
+   153   101x          foreach ($this->ackedAbove as [$ackedStart, $ackedEnd]) {
+   154    11x              $pieces = self::subtract($pieces, $ackedStart, $ackedEnd);
    155                 }
    156
+   157   101x          foreach ($pieces as [$pieceStart, $pieceEnd]) {
+   158    86x              $this->lost = self::merge($this->lost, $pieceStart, $pieceEnd);
    159                 }
    160
+   161   101x          return $pieces !== [];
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
+   226   561x      private function frame(int $start, int $length): Stream
    227             {
+   228   561x          $fin = $this->finalSize === $start + $length;
    229
+   230   561x          if ($fin) {
+   231   331x              $this->finSent = true;
+   232   331x              $this->finLost = false;
    233                 }
    234
+   235   561x          return new Stream($this->id, $start, substr($this->buffer, $start - $this->base, $length), $fin);
    236             }
    237
    238             /**
    239              * @param list<array{int, int}> $ranges
    240              *
    241              * @return list<array{int, int}>
    242              */
+   243   524x      private static function merge(array $ranges, int $start, int $end): array
    244             {
+   245   524x          $merged = [];
+   246   524x          $placed = false;
    247
+   248   524x          foreach ($ranges as [$rangeStart, $rangeEnd]) {
+   249    47x              if ($rangeEnd < $start) {
+   250    10x                  $merged[] = [$rangeStart, $rangeEnd];
+   251    47x              } elseif ($rangeStart > $end) {
+   252    12x                  if (!$placed) {
+   253    12x                      $merged[] = [$start, $end];
+   254    12x                      $placed = true;
    255                         }
+   256    12x                  $merged[] = [$rangeStart, $rangeEnd];
    257                     } else {
+   258    46x                  $start = min($start, $rangeStart);
+   259    46x                  $end = max($end, $rangeEnd);
    260                     }
    261                 }
    262
+   263   524x          if (!$placed) {
+   264   524x              $merged[] = [$start, $end];
    265                 }
    266
+   267   524x          return $merged;
    268             }
    269
    270             /**
    271              * @param list<array{int, int}> $ranges
    272              *
    273              * @return list<array{int, int}>
    274              */
+   275   513x      private static function subtract(array $ranges, int $start, int $end): array
    276             {
+   277   513x          $kept = [];
    278
+   279   513x          foreach ($ranges as [$rangeStart, $rangeEnd]) {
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
+   295   513x          return $kept;
    296             }
    297         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
