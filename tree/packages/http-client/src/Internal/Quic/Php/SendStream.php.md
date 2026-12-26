[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `SendStream.php`

# `packages/http-client/src/Internal/Quic/Php/SendStream.php`

**100.0%** of lines covered: 107 of 107.

[View on GitHub](https://github.com/psr-components/psr-components/blob/f73f301c6a9165a9123556eea4ac1898936cfd70/packages/http-client/src/Internal/Quic/Php/SendStream.php) at `f73f301`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-25 | no change | 100.0% | [#81 fix\(http-client\): hold at most 1 MiB of unacknowledged request data per HTTP/3 connection](https://github.com/psr-components/psr-components/pull/81) |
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
+    47   647x      public function __construct(public readonly int $id, int $maxStreamData, private readonly FlowCredit $connection)
     48             {
+    49   647x          $this->credit = new FlowCredit($maxStreamData);
     50             }
     51
+    52   631x      public function write(string $bytes, bool $fin): int
     53             {
+    54   631x          if ($this->reset instanceof ResetStream) {
+    55     3x              return 0;
     56                 }
     57
+    58   631x          if (null !== $this->finalSize) {
+    59     2x              throw new LogicException(\sprintf('Stream %d is already finished; write to a new stream.', $this->id));
     60                 }
     61
+    62   631x          $length = \strlen($bytes);
+    63   631x          $accepted = min($this->credit->want($length), $this->connection->want($length));
+    64   631x          $this->credit->consume($accepted);
+    65   631x          $this->connection->consume($accepted);
+    66   631x          $this->buffer .= $accepted === $length ? $bytes : substr($bytes, 0, $accepted);
+    67   631x          $this->written += $accepted;
     68
+    69   631x          if ($fin && $accepted === $length) {
+    70   371x              $this->finalSize = $this->written;
     71                 }
     72
+    73   631x          return $accepted;
     74             }
     75
+    76   615x      public function next(int $maxBytes): ?Stream
     77             {
+    78   615x          if ($this->reset instanceof ResetStream) {
+    79    16x              return null;
     80                 }
     81
+    82   615x          if ([] !== $this->lost && $maxBytes > 0) {
+    83    93x              [$start, $end] = $this->lost[0];
+    84    93x              $length = min($end - $start, $maxBytes);
     85
+    86    93x              if ($start + $length === $end) {
+    87    93x                  array_shift($this->lost);
     88                     } else {
+    89    16x                  $this->lost[0] = [$start + $length, $end];
     90                     }
     91
+    92    93x              return $this->frame($start, $length);
     93                 }
     94
+    95   615x          $length = min($this->written - $this->sent, $maxBytes);
     96
+    97   615x          if (0 === $length && ($this->finalSize !== $this->sent || ($this->finSent && !$this->finLost))) {
+    98   611x              return null;
     99                 }
    100
+   101   615x          $start = $this->sent;
+   102   615x          $this->sent += $length;
    103
+   104   615x          return $this->frame($start, $length);
    105             }
    106
+   107   570x      public function acked(int $offset, int $length, bool $fin): void
    108             {
+   109   570x          if ($this->reset instanceof ResetStream) {
+   110    18x              return;
    111                 }
    112
+   113   569x          $end = $offset + $length;
+   114   569x          $this->lost = self::subtract($this->lost, $offset, $end);
    115
+   116   569x          if ($fin) {
+   117   345x              $this->finAcked = true;
+   118   345x              $this->finLost = false;
    119                 }
    120
+   121   569x          $start = max($offset, $this->acked);
    122
+   123   569x          if ($start >= $end) {
+   124    28x              return;
    125                 }
    126
+   127   569x          $this->ackedAbove = self::merge($this->ackedAbove, $start, $end);
    128
+   129   569x          if ($this->ackedAbove[0][0] === $this->acked) {
+   130   569x              $this->acked = $this->ackedAbove[0][1];
+   131   569x              array_shift($this->ackedAbove);
    132                 }
    133
+   134   569x          if (2 * ($this->acked - $this->base) >= \strlen($this->buffer)) {
+   135   566x              $this->buffer = substr($this->buffer, $this->acked - $this->base);
+   136   566x              $this->base = $this->acked;
    137                 }
    138             }
    139
+   140   113x      public function lost(int $offset, int $length, bool $fin): bool
    141             {
+   142   113x          if ($this->reset instanceof ResetStream) {
+   143     1x              return false;
    144                 }
    145
+   146   113x          if ($fin && !$this->finAcked) {
+   147    22x              $this->finLost = true;
    148                 }
    149
+   150   113x          $start = max($offset, $this->acked);
+   151   113x          $pieces = $start < $offset + $length ? [[$start, $offset + $length]] : [];
    152
+   153   113x          foreach ($this->ackedAbove as [$ackedStart, $ackedEnd]) {
+   154    13x              $pieces = self::subtract($pieces, $ackedStart, $ackedEnd);
    155                 }
    156
+   157   113x          foreach ($pieces as [$pieceStart, $pieceEnd]) {
+   158    96x              $this->lost = self::merge($this->lost, $pieceStart, $pieceEnd);
    159                 }
    160
+   161   113x          return $pieces !== [];
    162             }
    163
+   164    73x      public function reset(int $code): ?ResetStream
    165             {
+   166    73x          if (!$this->reset instanceof ResetStream) {
+   167    73x              if ($this->done()) {
+   168    30x                  return null;
    169                     }
    170
+   171    43x              $this->reset = new ResetStream($this->id, $code, $this->written);
+   172    43x              $this->buffer = '';
+   173    43x              $this->lost = [];
+   174    43x              $this->ackedAbove = [];
    175                 }
    176
+   177    43x          return $this->reset;
    178             }
    179
+   180    30x      public function stopped(int $code): ?ResetStream
    181             {
+   182    30x          return $this->reset instanceof ResetStream ? null : $this->reset($code);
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
+   195    24x      public function writable(): int
    196             {
+   197    24x          if ($this->reset instanceof ResetStream || null !== $this->finalSize) {
+   198     2x              return 0;
    199                 }
    200
+   201    23x          return min($this->credit->available(), $this->connection->available());
    202             }
    203
+   204    34x      public function credit(int $maxStreamData): void
    205             {
+   206    34x          $this->credit->raise($maxStreamData);
    207             }
    208
+   209   429x      public function blocked(): ?StreamDataBlocked
    210             {
+   211   429x          $limit = $this->reset instanceof ResetStream ? null : $this->credit->blocked();
    212
+   213   429x          return null === $limit ? null : new StreamDataBlocked($this->id, $limit);
    214             }
    215
+   216   437x      public function done(): bool
    217             {
+   218   437x          return $this->reset instanceof ResetStream ? $this->resetAcked : $this->finAcked && $this->acked === $this->finalSize;
    219             }
    220
+   221    18x      public function buffered(): int
    222             {
+   223    18x          return \strlen($this->buffer);
    224             }
    225
+   226   366x      public function unacknowledged(): int
    227             {
+   228   366x          return $this->reset instanceof ResetStream ? 0 : $this->written - $this->acked;
    229             }
    230
+   231   615x      private function frame(int $start, int $length): Stream
    232             {
+   233   615x          $fin = $this->finalSize === $start + $length;
    234
+   235   615x          if ($fin) {
+   236   369x              $this->finSent = true;
+   237   369x              $this->finLost = false;
    238                 }
    239
+   240   615x          return new Stream($this->id, $start, substr($this->buffer, $start - $this->base, $length), $fin);
    241             }
    242
    243             /**
    244              * @param list<array{int, int}> $ranges
    245              *
    246              * @return list<array{int, int}>
    247              */
+   248   580x      private static function merge(array $ranges, int $start, int $end): array
    249             {
+   250   580x          $merged = [];
+   251   580x          $placed = false;
    252
+   253   580x          foreach ($ranges as [$rangeStart, $rangeEnd]) {
+   254    55x              if ($rangeEnd < $start) {
+   255    11x                  $merged[] = [$rangeStart, $rangeEnd];
+   256    55x              } elseif ($rangeStart > $end) {
+   257    14x                  if (!$placed) {
+   258    14x                      $merged[] = [$start, $end];
+   259    14x                      $placed = true;
    260                         }
+   261    14x                  $merged[] = [$rangeStart, $rangeEnd];
    262                     } else {
+   263    54x                  $start = min($start, $rangeStart);
+   264    54x                  $end = max($end, $rangeEnd);
    265                     }
    266                 }
    267
+   268   580x          if (!$placed) {
+   269   580x              $merged[] = [$start, $end];
    270                 }
    271
+   272   580x          return $merged;
    273             }
    274
    275             /**
    276              * @param list<array{int, int}> $ranges
    277              *
    278              * @return list<array{int, int}>
    279              */
+   280   569x      private static function subtract(array $ranges, int $start, int $end): array
    281             {
+   282   569x          $kept = [];
    283
+   284   569x          foreach ($ranges as [$rangeStart, $rangeEnd]) {
+   285    15x              if ($rangeEnd <= $start || $rangeStart >= $end) {
+   286    14x                  $kept[] = [$rangeStart, $rangeEnd];
    287
+   288    14x                  continue;
    289                     }
    290
+   291     5x              if ($rangeStart < $start) {
+   292     1x                  $kept[] = [$rangeStart, $start];
    293                     }
    294
+   295     5x              if ($rangeEnd > $end) {
+   296     2x                  $kept[] = [$end, $rangeEnd];
    297                     }
    298                 }
    299
+   300   569x          return $kept;
    301             }
    302         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
