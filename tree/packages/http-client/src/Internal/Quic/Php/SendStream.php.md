[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `SendStream.php`

# `packages/http-client/src/Internal/Quic/Php/SendStream.php`

**100.0%** of lines covered: 103 of 103.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4a5ccf33526c5fcd42569773039d4b91c673ebe/packages/http-client/src/Internal/Quic/Php/SendStream.php) at `b4a5ccf`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    47   516x      public function __construct(public readonly int $id, int $maxStreamData, private readonly FlowCredit $connection)
     48             {
+    49   516x          $this->credit = new FlowCredit($maxStreamData);
     50             }
     51
+    52   501x      public function write(string $bytes, bool $fin): int
     53             {
+    54   501x          if ($this->reset instanceof ResetStream) {
+    55     3x              return 0;
     56                 }
     57
+    58   501x          if (null !== $this->finalSize) {
+    59     1x              throw new LogicException(\sprintf('Stream %d is already finished; write to a new stream.', $this->id));
     60                 }
     61
+    62   501x          $length = \strlen($bytes);
+    63   501x          $accepted = min($this->credit->want($length), $this->connection->want($length));
+    64   501x          $this->credit->consume($accepted);
+    65   501x          $this->connection->consume($accepted);
+    66   501x          $this->buffer .= $accepted === $length ? $bytes : substr($bytes, 0, $accepted);
+    67   501x          $this->written += $accepted;
     68
+    69   501x          if ($fin && $accepted === $length) {
+    70   299x              $this->finalSize = $this->written;
     71                 }
     72
+    73   501x          return $accepted;
     74             }
     75
+    76   497x      public function next(int $maxBytes): ?Stream
     77             {
+    78   497x          if ($this->reset instanceof ResetStream) {
+    79    10x              return null;
     80                 }
     81
+    82   497x          if ([] !== $this->lost && $maxBytes > 0) {
+    83    63x              [$start, $end] = $this->lost[0];
+    84    63x              $length = min($end - $start, $maxBytes);
     85
+    86    63x              if ($start + $length === $end) {
+    87    63x                  array_shift($this->lost);
     88                     } else {
+    89    11x                  $this->lost[0] = [$start + $length, $end];
     90                     }
     91
+    92    63x              return $this->frame($start, $length);
     93                 }
     94
+    95   497x          $length = min($this->written - $this->sent, $maxBytes);
     96
+    97   497x          if (0 === $length && ($this->finalSize !== $this->sent || ($this->finSent && !$this->finLost))) {
+    98   494x              return null;
     99                 }
    100
+   101   497x          $start = $this->sent;
+   102   497x          $this->sent += $length;
    103
+   104   497x          return $this->frame($start, $length);
    105             }
    106
+   107   461x      public function acked(int $offset, int $length, bool $fin): void
    108             {
+   109   461x          if ($this->reset instanceof ResetStream) {
+   110    15x              return;
    111                 }
    112
+   113   460x          $end = $offset + $length;
+   114   460x          $this->lost = self::subtract($this->lost, $offset, $end);
    115
+   116   460x          if ($fin) {
+   117   284x              $this->finAcked = true;
+   118   284x              $this->finLost = false;
    119                 }
    120
+   121   460x          $start = max($offset, $this->acked);
    122
+   123   460x          if ($start >= $end) {
+   124    19x              return;
    125                 }
    126
+   127   460x          $this->ackedAbove = self::merge($this->ackedAbove, $start, $end);
    128
+   129   460x          if ($this->ackedAbove[0][0] === $this->acked) {
+   130   460x              $this->acked = $this->ackedAbove[0][1];
+   131   460x              array_shift($this->ackedAbove);
    132                 }
    133
+   134   460x          if (2 * ($this->acked - $this->base) >= \strlen($this->buffer)) {
+   135   459x              $this->buffer = substr($this->buffer, $this->acked - $this->base);
+   136   459x              $this->base = $this->acked;
    137                 }
    138             }
    139
+   140    78x      public function lost(int $offset, int $length, bool $fin): bool
    141             {
+   142    78x          if ($this->reset instanceof ResetStream) {
+   143     1x              return false;
    144                 }
    145
+   146    78x          if ($fin && !$this->finAcked) {
+   147    14x              $this->finLost = true;
    148                 }
    149
+   150    78x          $start = max($offset, $this->acked);
+   151    78x          $pieces = $start < $offset + $length ? [[$start, $offset + $length]] : [];
    152
+   153    78x          foreach ($this->ackedAbove as [$ackedStart, $ackedEnd]) {
+   154    10x              $pieces = self::subtract($pieces, $ackedStart, $ackedEnd);
    155                 }
    156
+   157    78x          foreach ($pieces as [$pieceStart, $pieceEnd]) {
+   158    66x              $this->lost = self::merge($this->lost, $pieceStart, $pieceEnd);
    159                 }
    160
+   161    78x          return $pieces !== [];
    162             }
    163
+   164    48x      public function reset(int $code): ResetStream
    165             {
+   166    48x          if (!$this->reset instanceof ResetStream) {
+   167    48x              $this->reset = new ResetStream($this->id, $code, $this->written);
+   168    48x              $this->buffer = '';
+   169    48x              $this->lost = [];
+   170    48x              $this->ackedAbove = [];
    171                 }
    172
+   173    48x          return $this->reset;
    174             }
    175
+   176    18x      public function stopped(int $code): ?ResetStream
    177             {
+   178    18x          return $this->done() || $this->reset instanceof ResetStream ? null : $this->reset($code);
    179             }
    180
+   181    34x      public function resetAcknowledged(): void
    182             {
+   183    34x          $this->resetAcked = $this->reset instanceof ResetStream;
    184             }
    185
+   186    13x      public function writable(): int
    187             {
+   188    13x          if ($this->reset instanceof ResetStream || null !== $this->finalSize) {
+   189     1x              return 0;
    190                 }
    191
+   192    12x          return min($this->credit->available(), $this->connection->available());
    193             }
    194
+   195    27x      public function credit(int $maxStreamData): void
    196             {
+   197    27x          $this->credit->raise($maxStreamData);
    198             }
    199
+   200   334x      public function blocked(): ?StreamDataBlocked
    201             {
+   202   334x          $limit = $this->reset instanceof ResetStream ? null : $this->credit->blocked();
    203
+   204   334x          return null === $limit ? null : new StreamDataBlocked($this->id, $limit);
    205             }
    206
+   207   341x      public function done(): bool
    208             {
+   209   341x          return $this->reset instanceof ResetStream ? $this->resetAcked : $this->finAcked && $this->acked === $this->finalSize;
    210             }
    211
+   212    10x      public function buffered(): int
    213             {
+   214    10x          return \strlen($this->buffer);
    215             }
    216
+   217   497x      private function frame(int $start, int $length): Stream
    218             {
+   219   497x          $fin = $this->finalSize === $start + $length;
    220
+   221   497x          if ($fin) {
+   222   297x              $this->finSent = true;
+   223   297x              $this->finLost = false;
    224                 }
    225
+   226   497x          return new Stream($this->id, $start, substr($this->buffer, $start - $this->base, $length), $fin);
    227             }
    228
    229             /**
    230              * @param list<array{int, int}> $ranges
    231              *
    232              * @return list<array{int, int}>
    233              */
+   234   466x      private static function merge(array $ranges, int $start, int $end): array
    235             {
+   236   466x          $merged = [];
+   237   466x          $placed = false;
    238
+   239   466x          foreach ($ranges as [$rangeStart, $rangeEnd]) {
+   240    37x              if ($rangeEnd < $start) {
+   241    10x                  $merged[] = [$rangeStart, $rangeEnd];
+   242    37x              } elseif ($rangeStart > $end) {
+   243    11x                  if (!$placed) {
+   244    11x                      $merged[] = [$start, $end];
+   245    11x                      $placed = true;
    246                         }
+   247    11x                  $merged[] = [$rangeStart, $rangeEnd];
    248                     } else {
+   249    36x                  $start = min($start, $rangeStart);
+   250    36x                  $end = max($end, $rangeEnd);
    251                     }
    252                 }
    253
+   254   466x          if (!$placed) {
+   255   466x              $merged[] = [$start, $end];
    256                 }
    257
+   258   466x          return $merged;
    259             }
    260
    261             /**
    262              * @param list<array{int, int}> $ranges
    263              *
    264              * @return list<array{int, int}>
    265              */
+   266   460x      private static function subtract(array $ranges, int $start, int $end): array
    267             {
+   268   460x          $kept = [];
    269
+   270   460x          foreach ($ranges as [$rangeStart, $rangeEnd]) {
+   271    12x              if ($rangeEnd <= $start || $rangeStart >= $end) {
+   272    11x                  $kept[] = [$rangeStart, $rangeEnd];
    273
+   274    11x                  continue;
    275                     }
    276
+   277     5x              if ($rangeStart < $start) {
+   278     1x                  $kept[] = [$rangeStart, $start];
    279                     }
    280
+   281     5x              if ($rangeEnd > $end) {
+   282     2x                  $kept[] = [$end, $rangeEnd];
    283                     }
    284                 }
    285
+   286   460x          return $kept;
    287             }
    288         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
