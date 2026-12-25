[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `ReceiveStream.php`

# `packages/http-client/src/Internal/Quic/Php/ReceiveStream.php`

**100.0%** of lines covered: 46 of 46.

[View on GitHub](https://github.com/psr-components/psr-components/blob/498f2cc857d4006fc2d07214ac7395068980c879/packages/http-client/src/Internal/Quic/Php/ReceiveStream.php) at `498f2cc`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
     31             private ?ReceivedRanges $received = null;
     32
+    33   455x      public function __construct(public readonly int $id, private readonly int $window)
     34             {
+    35   455x          $this->credit = new FlowCredit($window);
+    36   455x          $this->reassembly = new Reassembly($window, TransportError::FlowControlError);
     37             }
     38
+    39   413x      public function data(Stream $frame): int
     40             {
+    41   413x          $grown = $this->account($frame->offset + \strlen($frame->data), $frame->fin);
+    42   411x          $this->reassembly?->add($frame->offset, $frame->data);
+    43   411x          $this->received?->add($frame->offset, $frame->offset + \strlen($frame->data));
     44
+    45   411x          return $grown;
     46             }
     47
+    48    70x      public function reset(ResetStream $frame): int
     49             {
+    50    70x          $whole = $this->finished() || ($this->reassembly instanceof Reassembly && $this->reassembly->readOffset() + $this->reassembly->buffered() === $this->finalSize);
+    51    70x          $grown = $this->account($frame->finalSize, true);
     52
+    53    67x          if (!$whole) {
+    54    62x              $this->resetCode = $frame->errorCode;
+    55    62x              $this->reassembly = null;
     56                 }
     57
+    58    67x          return $grown;
     59             }
     60
+    61   392x      public function read(): string
     62             {
+    63   392x          if (!$this->reassembly instanceof Reassembly) {
+    64    14x              $this->resetRead = null !== $this->resetCode;
     65
+    66    14x              return '';
     67                 }
     68
+    69   387x          return $this->reassembly->read();
     70             }
     71
+    72   407x      public function finished(): bool
     73             {
+    74   407x          if (null !== $this->resetCode) {
+    75    59x              return true;
     76                 }
     77
+    78   407x          return $this->received instanceof ReceivedRanges ? null !== $this->finalSize && $this->received->covers($this->finalSize) : $this->consumed() === $this->finalSize;
     79             }
     80
+    81   348x      public function resetCode(): ?int
     82             {
+    83   348x          return $this->resetCode;
     84             }
     85
+    86    60x      public function stop(int $code): ?StopSending
     87             {
+    88    60x          if ($this->reassembly instanceof Reassembly) {
+    89    59x              $this->received = new ReceivedRanges($this->reassembly->ranges());
     90                 }
     91
+    92    60x          $this->reassembly = null;
     93
+    94    60x          if ($this->stop instanceof StopSending) {
+    95     3x              return null;
     96                 }
     97
+    98    60x          $this->stop = new StopSending($this->id, $code);
     99
+   100    60x          return null === $this->resetCode ? $this->stop : null;
    101             }
    102
+   103    10x      public function lostStop(): ?StopSending
    104             {
+   105    10x          return $this->finished() ? null : $this->stop;
    106             }
    107
+   108   425x      public function update(): ?MaxStreamData
    109             {
+   110   425x          if (null !== $this->finalSize) {
+   111   333x              return null;
    112                 }
    113
+   114   415x          $maximum = $this->credit->advance($this->consumed(), $this->window);
    115
+   116   415x          return null === $maximum ? null : new MaxStreamData($this->id, $maximum);
    117             }
    118
+   119     3x      public function maximum(): ?MaxStreamData
    120             {
+   121     3x          return null === $this->finalSize ? new MaxStreamData($this->id, $this->credit->limit()) : null;
    122             }
    123
+   124   430x      public function consumed(): int
    125             {
+   126   430x          return $this->reassembly?->readOffset() ?? $this->highest;
    127             }
    128
+   129   373x      public function done(): bool
    130             {
+   131   373x          return $this->finished() && (null === $this->resetCode || $this->resetRead || $this->stop instanceof StopSending);
    132             }
    133
+   134   415x      private function account(int $end, bool $fin): int
    135             {
+   136   415x          if (null !== $this->finalSize && ($end > $this->finalSize || ($fin && $end !== $this->finalSize))) {
+   137     5x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer sent stream %d data or a final size of %d against the final size %d it set; close the connection.', $this->id, $end, $this->finalSize));
    138                 }
    139
+   140   415x          if ($fin && $end < $this->highest) {
+   141     2x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer set stream %d final size to %d after sending data up to %d; close the connection.', $this->id, $end, $this->highest));
    142                 }
    143
+   144   415x          if ($end > $this->credit->limit()) {
+   145     5x              throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent stream %d data up to offset %d, beyond the MAX_STREAM_DATA %d we advertised; close the connection.', $this->id, $end, $this->credit->limit()));
    146                 }
    147
+   148   414x          $grown = max(0, $end - $this->highest);
+   149   414x          $this->highest += $grown;
    150
+   151   414x          if ($fin) {
+   152   343x              $this->finalSize = $end;
    153                 }
    154
+   155   414x          return $grown;
    156             }
    157         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
