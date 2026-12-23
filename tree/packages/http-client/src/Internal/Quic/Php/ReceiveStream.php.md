[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `ReceiveStream.php`

# `packages/http-client/src/Internal/Quic/Php/ReceiveStream.php`

**100.0%** of lines covered: 46 of 46.

[View on GitHub](https://github.com/psr-components/psr-components/blob/32115b2c8fe3ea067918e52286d43bf55a425069/packages/http-client/src/Internal/Quic/Php/ReceiveStream.php) at `32115b2`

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
+    33   399x      public function __construct(public readonly int $id, private readonly int $window)
     34             {
+    35   399x          $this->credit = new FlowCredit($window);
+    36   399x          $this->reassembly = new Reassembly($window, TransportError::FlowControlError);
     37             }
     38
+    39   364x      public function data(Stream $frame): int
     40             {
+    41   364x          $grown = $this->account($frame->offset + \strlen($frame->data), $frame->fin);
+    42   362x          $this->reassembly?->add($frame->offset, $frame->data);
+    43   362x          $this->received?->add($frame->offset, $frame->offset + \strlen($frame->data));
     44
+    45   362x          return $grown;
     46             }
     47
+    48    55x      public function reset(ResetStream $frame): int
     49             {
+    50    55x          $finished = $this->finished();
+    51    55x          $grown = $this->account($frame->finalSize, true);
     52
+    53    52x          if (!$finished) {
+    54    50x              $this->resetCode = $frame->errorCode;
+    55    50x              $this->reassembly = null;
     56                 }
     57
+    58    52x          return $grown;
     59             }
     60
+    61   345x      public function read(): string
     62             {
+    63   345x          if (!$this->reassembly instanceof Reassembly) {
+    64    11x              $this->resetRead = null !== $this->resetCode;
     65
+    66    11x              return '';
     67                 }
     68
+    69   340x          return $this->reassembly->read();
     70             }
     71
+    72   358x      public function finished(): bool
     73             {
+    74   358x          if (null !== $this->resetCode) {
+    75    47x              return true;
     76                 }
     77
+    78   358x          return $this->received instanceof ReceivedRanges ? null !== $this->finalSize && $this->received->covers($this->finalSize) : $this->consumed() === $this->finalSize;
     79             }
     80
+    81   304x      public function resetCode(): ?int
     82             {
+    83   304x          return $this->resetCode;
     84             }
     85
+    86    57x      public function stop(int $code): ?StopSending
     87             {
+    88    57x          if ($this->reassembly instanceof Reassembly) {
+    89    56x              $this->received = new ReceivedRanges($this->reassembly->ranges());
     90                 }
     91
+    92    57x          $this->reassembly = null;
     93
+    94    57x          if ($this->stop instanceof StopSending) {
+    95     3x              return null;
     96                 }
     97
+    98    57x          $this->stop = new StopSending($this->id, $code);
     99
+   100    57x          return null === $this->resetCode ? $this->stop : null;
    101             }
    102
+   103    10x      public function lostStop(): ?StopSending
    104             {
+   105    10x          return $this->finished() ? null : $this->stop;
    106             }
    107
+   108   369x      public function update(): ?MaxStreamData
    109             {
+   110   369x          if (null !== $this->finalSize) {
+   111   292x              return null;
    112                 }
    113
+   114   359x          $maximum = $this->credit->advance($this->consumed(), $this->window);
    115
+   116   359x          return null === $maximum ? null : new MaxStreamData($this->id, $maximum);
    117             }
    118
+   119     2x      public function maximum(): ?MaxStreamData
    120             {
+   121     2x          return null === $this->finalSize ? new MaxStreamData($this->id, $this->credit->limit()) : null;
    122             }
    123
+   124   374x      public function consumed(): int
    125             {
+   126   374x          return $this->reassembly?->readOffset() ?? $this->highest;
    127             }
    128
+   129   328x      public function done(): bool
    130             {
+   131   328x          return $this->finished() && (null === $this->resetCode || $this->resetRead || $this->stop instanceof StopSending);
    132             }
    133
+   134   366x      private function account(int $end, bool $fin): int
    135             {
+   136   366x          if (null !== $this->finalSize && ($end > $this->finalSize || ($fin && $end !== $this->finalSize))) {
+   137     5x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer sent stream %d data or a final size of %d against the final size %d it set; close the connection.', $this->id, $end, $this->finalSize));
    138                 }
    139
+   140   366x          if ($fin && $end < $this->highest) {
+   141     2x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer set stream %d final size to %d after sending data up to %d; close the connection.', $this->id, $end, $this->highest));
    142                 }
    143
+   144   366x          if ($end > $this->credit->limit()) {
+   145     4x              throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent stream %d data up to offset %d, beyond the MAX_STREAM_DATA %d we advertised; close the connection.', $this->id, $end, $this->credit->limit()));
    146                 }
    147
+   148   365x          $grown = max(0, $end - $this->highest);
+   149   365x          $this->highest += $grown;
    150
+   151   365x          if ($fin) {
+   152   302x              $this->finalSize = $end;
    153                 }
    154
+   155   365x          return $grown;
    156             }
    157         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
