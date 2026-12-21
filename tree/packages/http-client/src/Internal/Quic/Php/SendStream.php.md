[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `SendStream.php`

# `packages/http-client/src/Internal/Quic/Php/SendStream.php`

**100.0%** of lines covered: 101 of 101.

[View on GitHub](https://github.com/psr-components/psr-components/blob/999cced9e4574403523e93006c90cf758bb79ce6/packages/http-client/src/Internal/Quic/Php/SendStream.php) at `999cced`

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
+    45   187x      public function __construct(public readonly int $id, int $maxStreamData, private readonly FlowCredit $connection)
     46             {
+    47   187x          $this->credit = new FlowCredit($maxStreamData);
     48             }
     49
+    50   173x      public function write(string $bytes, bool $fin): int
     51             {
+    52   173x          if ($this->reset instanceof ResetStream) {
+    53     3x              return 0;
     54                 }
     55
+    56   173x          if (null !== $this->finalSize) {
+    57     1x              throw new LogicException(\sprintf('Stream %d is already finished; write to a new stream.', $this->id));
     58                 }
     59
+    60   173x          $length = \strlen($bytes);
+    61   173x          $accepted = min($this->credit->want($length), $this->connection->want($length));
+    62   173x          $this->credit->consume($accepted);
+    63   173x          $this->connection->consume($accepted);
+    64   173x          $this->buffer .= $accepted === $length ? $bytes : substr($bytes, 0, $accepted);
+    65   173x          $this->written += $accepted;
     66
+    67   173x          if ($fin && $accepted === $length) {
+    68    39x              $this->finalSize = $this->written;
     69                 }
     70
+    71   173x          return $accepted;
     72             }
     73
+    74   169x      public function next(int $maxBytes): ?Stream
     75             {
+    76   169x          if ($this->reset instanceof ResetStream) {
+    77     3x              return null;
     78                 }
     79
+    80   169x          if ([] !== $this->lost && $maxBytes > 0) {
+    81    37x              [$start, $end] = $this->lost[0];
+    82    37x              $length = min($end - $start, $maxBytes);
     83
+    84    37x              if ($start + $length === $end) {
+    85    37x                  array_shift($this->lost);
     86                     } else {
+    87    10x                  $this->lost[0] = [$start + $length, $end];
     88                     }
     89
+    90    37x              return $this->frame($start, $length);
     91                 }
     92
+    93   169x          $length = min($this->written - $this->sent, $maxBytes);
     94
+    95   169x          if (0 === $length && ($this->finalSize !== $this->sent || ($this->finSent && !$this->finLost))) {
+    96   166x              return null;
     97                 }
     98
+    99   169x          $start = $this->sent;
+   100   169x          $this->sent += $length;
    101
+   102   169x          return $this->frame($start, $length);
    103             }
    104
+   105   156x      public function acked(int $offset, int $length, bool $fin): void
    106             {
+   107   156x          if ($this->reset instanceof ResetStream) {
+   108     3x              return;
    109                 }
    110
+   111   155x          $end = $offset + $length;
+   112   155x          $this->lost = self::subtract($this->lost, $offset, $end);
    113
+   114   155x          if ($fin) {
+   115    30x              $this->finAcked = true;
+   116    30x              $this->finLost = false;
    117                 }
    118
+   119   155x          $start = max($offset, $this->acked);
    120
+   121   155x          if ($start >= $end) {
+   122     3x              return;
    123                 }
    124
+   125   155x          $this->ackedAbove = self::merge($this->ackedAbove, $start, $end);
    126
+   127   155x          if ($this->ackedAbove[0][0] === $this->acked) {
+   128   155x              $this->acked = $this->ackedAbove[0][1];
+   129   155x              array_shift($this->ackedAbove);
    130                 }
    131
+   132   155x          if (2 * ($this->acked - $this->base) >= \strlen($this->buffer)) {
+   133   154x              $this->buffer = substr($this->buffer, $this->acked - $this->base);
+   134   154x              $this->base = $this->acked;
    135                 }
    136             }
    137
+   138    47x      public function lost(int $offset, int $length, bool $fin): void
    139             {
+   140    47x          if ($this->reset instanceof ResetStream) {
+   141     1x              return;
    142                 }
    143
+   144    47x          if ($fin && !$this->finAcked) {
+   145     6x              $this->finLost = true;
    146                 }
    147
+   148    47x          $start = max($offset, $this->acked);
+   149    47x          $pieces = $start < $offset + $length ? [[$start, $offset + $length]] : [];
    150
+   151    47x          foreach ($this->ackedAbove as [$ackedStart, $ackedEnd]) {
+   152    10x              $pieces = self::subtract($pieces, $ackedStart, $ackedEnd);
    153                 }
    154
+   155    47x          foreach ($pieces as [$pieceStart, $pieceEnd]) {
+   156    38x              $this->lost = self::merge($this->lost, $pieceStart, $pieceEnd);
    157                 }
    158             }
    159
+   160     8x      public function reset(int $code): ResetStream
    161             {
+   162     8x          if (!$this->reset instanceof ResetStream) {
+   163     8x              $this->reset = new ResetStream($this->id, $code, $this->written);
+   164     8x              $this->buffer = '';
+   165     8x              $this->lost = [];
+   166     8x              $this->ackedAbove = [];
    167                 }
    168
+   169     8x          return $this->reset;
    170             }
    171
+   172     6x      public function stopped(int $code): ?ResetStream
    173             {
+   174     6x          return $this->done() ? null : $this->reset($code);
    175             }
    176
+   177     3x      public function writable(): int
    178             {
+   179     3x          if ($this->reset instanceof ResetStream || null !== $this->finalSize) {
+   180     1x              return 0;
    181                 }
    182
+   183     2x          return min($this->credit->available(), $this->connection->available());
    184             }
    185
+   186    24x      public function credit(int $maxStreamData): void
    187             {
+   188    24x          $this->credit->raise($maxStreamData);
    189             }
    190
+   191    63x      public function blocked(): ?StreamDataBlocked
    192             {
+   193    63x          $limit = $this->reset instanceof ResetStream ? null : $this->credit->blocked();
    194
+   195    63x          return null === $limit ? null : new StreamDataBlocked($this->id, $limit);
    196             }
    197
+   198    70x      public function done(): bool
    199             {
+   200    70x          return $this->reset instanceof ResetStream || ($this->finAcked && $this->acked === $this->finalSize);
    201             }
    202
+   203    10x      public function buffered(): int
    204             {
+   205    10x          return \strlen($this->buffer);
    206             }
    207
+   208   169x      private function frame(int $start, int $length): Stream
    209             {
+   210   169x          $fin = $this->finalSize === $start + $length;
    211
+   212   169x          if ($fin) {
+   213    37x              $this->finSent = true;
+   214    37x              $this->finLost = false;
    215                 }
    216
+   217   169x          return new Stream($this->id, $start, substr($this->buffer, $start - $this->base, $length), $fin);
    218             }
    219
    220             /**
    221              * @param list<array{int, int}> $ranges
    222              *
    223              * @return list<array{int, int}>
    224              */
+   225   159x      private static function merge(array $ranges, int $start, int $end): array
    226             {
+   227   159x          $merged = [];
+   228   159x          $placed = false;
    229
+   230   159x          foreach ($ranges as [$rangeStart, $rangeEnd]) {
+   231    11x              if ($rangeEnd < $start) {
+   232    10x                  $merged[] = [$rangeStart, $rangeEnd];
+   233    11x              } elseif ($rangeStart > $end) {
+   234    11x                  if (!$placed) {
+   235    11x                      $merged[] = [$start, $end];
+   236    11x                      $placed = true;
    237                         }
+   238    11x                  $merged[] = [$rangeStart, $rangeEnd];
    239                     } else {
+   240    10x                  $start = min($start, $rangeStart);
+   241    10x                  $end = max($end, $rangeEnd);
    242                     }
    243                 }
    244
+   245   159x          if (!$placed) {
+   246   159x              $merged[] = [$start, $end];
    247                 }
    248
+   249   159x          return $merged;
    250             }
    251
    252             /**
    253              * @param list<array{int, int}> $ranges
    254              *
    255              * @return list<array{int, int}>
    256              */
+   257   155x      private static function subtract(array $ranges, int $start, int $end): array
    258             {
+   259   155x          $kept = [];
    260
+   261   155x          foreach ($ranges as [$rangeStart, $rangeEnd]) {
+   262    11x              if ($rangeEnd <= $start || $rangeStart >= $end) {
+   263    11x                  $kept[] = [$rangeStart, $rangeEnd];
    264
+   265    11x                  continue;
    266                     }
    267
+   268     1x              if ($rangeStart < $start) {
+   269     1x                  $kept[] = [$rangeStart, $start];
    270                     }
    271
+   272     1x              if ($rangeEnd > $end) {
+   273     1x                  $kept[] = [$end, $rangeEnd];
    274                     }
    275                 }
    276
+   277   155x          return $kept;
    278             }
    279         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
