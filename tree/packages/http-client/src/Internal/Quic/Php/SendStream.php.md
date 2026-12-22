[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `SendStream.php`

# `packages/http-client/src/Internal/Quic/Php/SendStream.php`

**100.0%** of lines covered: 101 of 101.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/http-client/src/Internal/Quic/Php/SendStream.php) at `ec97527`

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
+    45   437x      public function __construct(public readonly int $id, int $maxStreamData, private readonly FlowCredit $connection)
     46             {
+    47   437x          $this->credit = new FlowCredit($maxStreamData);
     48             }
     49
+    50   422x      public function write(string $bytes, bool $fin): int
     51             {
+    52   422x          if ($this->reset instanceof ResetStream) {
+    53     3x              return 0;
     54                 }
     55
+    56   422x          if (null !== $this->finalSize) {
+    57     1x              throw new LogicException(\sprintf('Stream %d is already finished; write to a new stream.', $this->id));
     58                 }
     59
+    60   422x          $length = \strlen($bytes);
+    61   422x          $accepted = min($this->credit->want($length), $this->connection->want($length));
+    62   422x          $this->credit->consume($accepted);
+    63   422x          $this->connection->consume($accepted);
+    64   422x          $this->buffer .= $accepted === $length ? $bytes : substr($bytes, 0, $accepted);
+    65   422x          $this->written += $accepted;
     66
+    67   422x          if ($fin && $accepted === $length) {
+    68   261x              $this->finalSize = $this->written;
     69                 }
     70
+    71   422x          return $accepted;
     72             }
     73
+    74   418x      public function next(int $maxBytes): ?Stream
     75             {
+    76   418x          if ($this->reset instanceof ResetStream) {
+    77     9x              return null;
     78                 }
     79
+    80   418x          if ([] !== $this->lost && $maxBytes > 0) {
+    81    40x              [$start, $end] = $this->lost[0];
+    82    40x              $length = min($end - $start, $maxBytes);
     83
+    84    40x              if ($start + $length === $end) {
+    85    40x                  array_shift($this->lost);
     86                     } else {
+    87    10x                  $this->lost[0] = [$start + $length, $end];
     88                     }
     89
+    90    40x              return $this->frame($start, $length);
     91                 }
     92
+    93   418x          $length = min($this->written - $this->sent, $maxBytes);
     94
+    95   418x          if (0 === $length && ($this->finalSize !== $this->sent || ($this->finSent && !$this->finLost))) {
+    96   415x              return null;
     97                 }
     98
+    99   418x          $start = $this->sent;
+   100   418x          $this->sent += $length;
    101
+   102   418x          return $this->frame($start, $length);
    103             }
    104
+   105   398x      public function acked(int $offset, int $length, bool $fin): void
    106             {
+   107   398x          if ($this->reset instanceof ResetStream) {
+   108     7x              return;
    109                 }
    110
+   111   397x          $end = $offset + $length;
+   112   397x          $this->lost = self::subtract($this->lost, $offset, $end);
    113
+   114   397x          if ($fin) {
+   115   251x              $this->finAcked = true;
+   116   251x              $this->finLost = false;
    117                 }
    118
+   119   397x          $start = max($offset, $this->acked);
    120
+   121   397x          if ($start >= $end) {
+   122     3x              return;
    123                 }
    124
+   125   397x          $this->ackedAbove = self::merge($this->ackedAbove, $start, $end);
    126
+   127   397x          if ($this->ackedAbove[0][0] === $this->acked) {
+   128   397x              $this->acked = $this->ackedAbove[0][1];
+   129   397x              array_shift($this->ackedAbove);
    130                 }
    131
+   132   397x          if (2 * ($this->acked - $this->base) >= \strlen($this->buffer)) {
+   133   396x              $this->buffer = substr($this->buffer, $this->acked - $this->base);
+   134   396x              $this->base = $this->acked;
    135                 }
    136             }
    137
+   138    51x      public function lost(int $offset, int $length, bool $fin): void
    139             {
+   140    51x          if ($this->reset instanceof ResetStream) {
+   141     1x              return;
    142                 }
    143
+   144    51x          if ($fin && !$this->finAcked) {
+   145     8x              $this->finLost = true;
    146                 }
    147
+   148    51x          $start = max($offset, $this->acked);
+   149    51x          $pieces = $start < $offset + $length ? [[$start, $offset + $length]] : [];
    150
+   151    51x          foreach ($this->ackedAbove as [$ackedStart, $ackedEnd]) {
+   152    10x              $pieces = self::subtract($pieces, $ackedStart, $ackedEnd);
    153                 }
    154
+   155    51x          foreach ($pieces as [$pieceStart, $pieceEnd]) {
+   156    41x              $this->lost = self::merge($this->lost, $pieceStart, $pieceEnd);
    157                 }
    158             }
    159
+   160    42x      public function reset(int $code): ResetStream
    161             {
+   162    42x          if (!$this->reset instanceof ResetStream) {
+   163    42x              $this->reset = new ResetStream($this->id, $code, $this->written);
+   164    42x              $this->buffer = '';
+   165    42x              $this->lost = [];
+   166    42x              $this->ackedAbove = [];
    167                 }
    168
+   169    42x          return $this->reset;
    170             }
    171
+   172    15x      public function stopped(int $code): ?ResetStream
    173             {
+   174    15x          return $this->done() ? null : $this->reset($code);
    175             }
    176
+   177    13x      public function writable(): int
    178             {
+   179    13x          if ($this->reset instanceof ResetStream || null !== $this->finalSize) {
+   180     1x              return 0;
    181                 }
    182
+   183    12x          return min($this->credit->available(), $this->connection->available());
    184             }
    185
+   186    26x      public function credit(int $maxStreamData): void
    187             {
+   188    26x          $this->credit->raise($maxStreamData);
    189             }
    190
+   191   294x      public function blocked(): ?StreamDataBlocked
    192             {
+   193   294x          $limit = $this->reset instanceof ResetStream ? null : $this->credit->blocked();
    194
+   195   294x          return null === $limit ? null : new StreamDataBlocked($this->id, $limit);
    196             }
    197
+   198   301x      public function done(): bool
    199             {
+   200   301x          return $this->reset instanceof ResetStream || ($this->finAcked && $this->acked === $this->finalSize);
    201             }
    202
+   203    10x      public function buffered(): int
    204             {
+   205    10x          return \strlen($this->buffer);
    206             }
    207
+   208   418x      private function frame(int $start, int $length): Stream
    209             {
+   210   418x          $fin = $this->finalSize === $start + $length;
    211
+   212   418x          if ($fin) {
+   213   259x              $this->finSent = true;
+   214   259x              $this->finLost = false;
    215                 }
    216
+   217   418x          return new Stream($this->id, $start, substr($this->buffer, $start - $this->base, $length), $fin);
    218             }
    219
    220             /**
    221              * @param list<array{int, int}> $ranges
    222              *
    223              * @return list<array{int, int}>
    224              */
+   225   401x      private static function merge(array $ranges, int $start, int $end): array
    226             {
+   227   401x          $merged = [];
+   228   401x          $placed = false;
    229
+   230   401x          foreach ($ranges as [$rangeStart, $rangeEnd]) {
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
+   245   401x          if (!$placed) {
+   246   401x              $merged[] = [$start, $end];
    247                 }
    248
+   249   401x          return $merged;
    250             }
    251
    252             /**
    253              * @param list<array{int, int}> $ranges
    254              *
    255              * @return list<array{int, int}>
    256              */
+   257   397x      private static function subtract(array $ranges, int $start, int $end): array
    258             {
+   259   397x          $kept = [];
    260
+   261   397x          foreach ($ranges as [$rangeStart, $rangeEnd]) {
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
+   277   397x          return $kept;
    278             }
    279         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
