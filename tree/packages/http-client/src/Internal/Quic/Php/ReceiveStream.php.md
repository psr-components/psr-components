[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `ReceiveStream.php`

# `packages/http-client/src/Internal/Quic/Php/ReceiveStream.php`

**100.0%** of lines covered: 49 of 49.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/http-client/src/Internal/Quic/Php/ReceiveStream.php) at `ffb040d`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-26 | no change | 100.0% | [#96 fix\(http-client\): resend a lost STOP\_SENDING and report factory and body sink failures precisely](https://github.com/psr-components/psr-components/pull/96) |
| 2026-12-25 | no change | 100.0% | [#92 fix\(http-client\): fair HTTP/3 uploads, resets that prove a response began, ASCII-only certificate names](https://github.com/psr-components/psr-components/pull/92) |
| 2026-12-25 | no change | 100.0% | [#89 fix\(http-client\): close four low-severity findings in the PHP QUIC transport](https://github.com/psr-components/psr-components/pull/89) |
| 2026-12-23 | no change | 100.0% | [#62 fix\(http-client\): tighten QUIC stream resets, probes and ACKs, and the TLS suite list](https://github.com/psr-components/psr-components/pull/62) |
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
      7         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
      8         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
      9         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
     10         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
     11
     12         /**
     13          * @internal
     14          */
     15         final class ReceiveStream
     16         {
     17             private readonly FlowCredit $credit;
     18
     19             private ?Reassembly $reassembly;
     20
     21             private int $highest = 0;
     22
     23             private ?int $finalSize = null;
     24
     25             private ?int $resetCode = null;
     26
     27             private bool $resetRead = false;
     28
     29             private ?StopSending $stop = null;
     30
     31             private bool $stopAcknowledged = false;
     32
     33             private int $contiguous = 0;
     34
+    35   491x      public function __construct(public readonly int $id, private readonly int $window)
     36             {
+    37   491x          $this->credit = new FlowCredit($window);
+    38   491x          $this->reassembly = new Reassembly($window, TransportError::FlowControlError);
     39             }
     40
+    41   445x      public function data(Stream $frame): int
     42             {
+    43   445x          $end = $frame->offset + \strlen($frame->data);
+    44   445x          $grown = $this->account($end, $frame->fin);
+    45   443x          $this->reassembly?->add($frame->offset, $frame->data);
     46
+    47   443x          if ($frame->offset <= $this->contiguous && $end > $this->contiguous) {
+    48   434x              $this->contiguous = $end;
     49                 }
     50
+    51   443x          return $grown;
     52             }
     53
+    54    81x      public function reset(ResetStream $frame): int
     55             {
+    56    81x          $whole = $this->finished() || ($this->reassembly instanceof Reassembly && $this->reassembly->readOffset() + $this->reassembly->buffered() === $this->finalSize);
+    57    81x          $grown = $this->account($frame->finalSize, true);
     58
+    59    77x          if (!$whole) {
+    60    72x              $this->resetCode = $frame->errorCode;
+    61    72x              $this->reassembly = null;
     62                 }
     63
+    64    77x          return $grown;
     65             }
     66
+    67   416x      public function read(): string
     68             {
+    69   416x          if (!$this->reassembly instanceof Reassembly) {
+    70    19x              $this->resetRead = null !== $this->resetCode;
     71
+    72    19x              return '';
     73                 }
     74
+    75   410x          return $this->reassembly->read();
     76             }
     77
+    78   433x      public function finished(): bool
     79             {
+    80   433x          return null !== $this->resetCode || $this->consumed() === $this->finalSize;
     81             }
     82
+    83   367x      public function resetCode(): ?int
     84             {
+    85   367x          return $this->resetCode;
     86             }
     87
+    88    19x      public function resetFinalSize(): ?int
     89             {
+    90    19x          return null === $this->resetCode ? null : $this->finalSize;
     91             }
     92
+    93    76x      public function stop(int $code): ?StopSending
     94             {
+    95    76x          if ($this->reassembly instanceof Reassembly) {
+    96    75x              $this->contiguous = $this->reassembly->readOffset() + \strlen($this->reassembly->read());
+    97    75x              $this->reassembly = null;
     98                 }
     99
+   100    76x          if ($this->stop instanceof StopSending) {
+   101     3x              return null;
    102                 }
    103
+   104    76x          $this->stop = new StopSending($this->id, $code);
    105
+   106    76x          return null === $this->resetCode ? $this->stop : null;
    107             }
    108
+   109    16x      public function lostStop(): ?StopSending
    110             {
+   111    16x          return $this->settled() ? null : $this->stop;
    112             }
    113
+   114    38x      public function stopAcknowledged(): void
    115             {
+   116    38x          $this->stopAcknowledged = true;
    117             }
    118
+   119   459x      public function update(): ?MaxStreamData
    120             {
+   121   459x          if (null !== $this->finalSize) {
+   122   356x              return null;
    123                 }
    124
+   125   445x          $maximum = $this->credit->advance($this->consumed(), $this->window);
    126
+   127   445x          return null === $maximum ? null : new MaxStreamData($this->id, $maximum);
    128             }
    129
+   130     3x      public function maximum(): ?MaxStreamData
    131             {
+   132     3x          return null === $this->finalSize ? new MaxStreamData($this->id, $this->credit->limit()) : null;
    133             }
    134
+   135   467x      public function consumed(): int
    136             {
+   137   467x          return $this->reassembly?->readOffset() ?? $this->highest;
    138             }
    139
+   140   399x      public function done(): bool
    141             {
+   142   399x          return $this->finished() && (null === $this->resetCode ? !$this->stop instanceof StopSending || $this->settled() : $this->resetRead || $this->stop instanceof StopSending);
    143             }
    144
+   145    20x      private function settled(): bool
    146             {
+   147    20x          return null !== $this->resetCode || $this->stopAcknowledged || $this->contiguous === $this->finalSize;
    148             }
    149
+   150   447x      private function account(int $end, bool $fin): int
    151             {
+   152   447x          if (null !== $this->finalSize && ($end > $this->finalSize || ($fin && $end !== $this->finalSize))) {
+   153     8x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer sent stream %d data or a final size of %d against the final size %d it set; close the connection.', $this->id, $end, $this->finalSize));
    154                 }
    155
+   156   447x          if ($fin && $end < $this->highest) {
+   157     4x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer set stream %d final size to %d after sending data up to %d; close the connection.', $this->id, $end, $this->highest));
    158                 }
    159
+   160   447x          if ($end > $this->credit->limit()) {
+   161     5x              throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent stream %d data up to offset %d, beyond the MAX_STREAM_DATA %d we advertised; close the connection.', $this->id, $end, $this->credit->limit()));
    162                 }
    163
+   164   446x          $grown = max(0, $end - $this->highest);
+   165   446x          $this->highest += $grown;
    166
+   167   446x          if ($fin) {
+   168   366x              $this->finalSize = $end;
    169                 }
    170
+   171   446x          return $grown;
    172             }
    173         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
