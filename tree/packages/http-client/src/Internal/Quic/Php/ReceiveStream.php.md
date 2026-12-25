[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `ReceiveStream.php`

# `packages/http-client/src/Internal/Quic/Php/ReceiveStream.php`

**100.0%** of lines covered: 41 of 41.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ad541fd30f54a801e51c1966934db1bb2ecaf492/packages/http-client/src/Internal/Quic/Php/ReceiveStream.php) at `ad541fd`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    31   466x      public function __construct(public readonly int $id, private readonly int $window)
     32             {
+    33   466x          $this->credit = new FlowCredit($window);
+    34   466x          $this->reassembly = new Reassembly($window, TransportError::FlowControlError);
     35             }
     36
+    37   423x      public function data(Stream $frame): int
     38             {
+    39   423x          $grown = $this->account($frame->offset + \strlen($frame->data), $frame->fin);
+    40   421x          $this->reassembly?->add($frame->offset, $frame->data);
     41
+    42   421x          return $grown;
     43             }
     44
+    45    74x      public function reset(ResetStream $frame): int
     46             {
+    47    74x          $whole = $this->finished() || ($this->reassembly instanceof Reassembly && $this->reassembly->readOffset() + $this->reassembly->buffered() === $this->finalSize);
+    48    74x          $grown = $this->account($frame->finalSize, true);
     49
+    50    70x          if (!$whole) {
+    51    65x              $this->resetCode = $frame->errorCode;
+    52    65x              $this->reassembly = null;
     53                 }
     54
+    55    70x          return $grown;
     56             }
     57
+    58   397x      public function read(): string
     59             {
+    60   397x          if (!$this->reassembly instanceof Reassembly) {
+    61    19x              $this->resetRead = null !== $this->resetCode;
     62
+    63    19x              return '';
     64                 }
     65
+    66   391x          return $this->reassembly->read();
     67             }
     68
+    69   417x      public function finished(): bool
     70             {
+    71   417x          return null !== $this->resetCode || $this->consumed() === $this->finalSize;
     72             }
     73
+    74   349x      public function resetCode(): ?int
     75             {
+    76   349x          return $this->resetCode;
     77             }
     78
+    79    66x      public function stop(int $code): ?StopSending
     80             {
+    81    66x          $this->reassembly = null;
     82
+    83    66x          if ($this->stop instanceof StopSending) {
+    84     3x              return null;
     85                 }
     86
+    87    66x          $this->stop = new StopSending($this->id, $code);
     88
+    89    66x          return null === $this->resetCode ? $this->stop : null;
     90             }
     91
+    92    11x      public function lostStop(): ?StopSending
     93             {
+    94    11x          return $this->finished() ? null : $this->stop;
     95             }
     96
+    97   434x      public function update(): ?MaxStreamData
     98             {
+    99   434x          if (null !== $this->finalSize) {
+   100   341x              return null;
    101                 }
    102
+   103   422x          $maximum = $this->credit->advance($this->consumed(), $this->window);
    104
+   105   422x          return null === $maximum ? null : new MaxStreamData($this->id, $maximum);
    106             }
    107
+   108     2x      public function maximum(): ?MaxStreamData
    109             {
+   110     2x          return null === $this->finalSize ? new MaxStreamData($this->id, $this->credit->limit()) : null;
    111             }
    112
+   113   442x      public function consumed(): int
    114             {
+   115   442x          return $this->reassembly?->readOffset() ?? $this->highest;
    116             }
    117
+   118   380x      public function done(): bool
    119             {
+   120   380x          return $this->finished() && (null === $this->resetCode || $this->resetRead || $this->stop instanceof StopSending);
    121             }
    122
+   123   425x      private function account(int $end, bool $fin): int
    124             {
+   125   425x          if (null !== $this->finalSize && ($end > $this->finalSize || ($fin && $end !== $this->finalSize))) {
+   126     8x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer sent stream %d data or a final size of %d against the final size %d it set; close the connection.', $this->id, $end, $this->finalSize));
    127                 }
    128
+   129   425x          if ($fin && $end < $this->highest) {
+   130     4x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer set stream %d final size to %d after sending data up to %d; close the connection.', $this->id, $end, $this->highest));
    131                 }
    132
+   133   425x          if ($end > $this->credit->limit()) {
+   134     5x              throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent stream %d data up to offset %d, beyond the MAX_STREAM_DATA %d we advertised; close the connection.', $this->id, $end, $this->credit->limit()));
    135                 }
    136
+   137   424x          $grown = max(0, $end - $this->highest);
+   138   424x          $this->highest += $grown;
    139
+   140   424x          if ($fin) {
+   141   350x              $this->finalSize = $end;
    142                 }
    143
+   144   424x          return $grown;
    145             }
    146         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
