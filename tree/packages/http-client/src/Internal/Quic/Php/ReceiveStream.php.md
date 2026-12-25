[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `ReceiveStream.php`

# `packages/http-client/src/Internal/Quic/Php/ReceiveStream.php`

**100.0%** of lines covered: 41 of 41.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2eb68e9b9c43112d92e7980a9a4b101f58d00f8c/packages/http-client/src/Internal/Quic/Php/ReceiveStream.php) at `2eb68e9`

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
+    31   463x      public function __construct(public readonly int $id, private readonly int $window)
     32             {
+    33   463x          $this->credit = new FlowCredit($window);
+    34   463x          $this->reassembly = new Reassembly($window, TransportError::FlowControlError);
     35             }
     36
+    37   420x      public function data(Stream $frame): int
     38             {
+    39   420x          $grown = $this->account($frame->offset + \strlen($frame->data), $frame->fin);
+    40   418x          $this->reassembly?->add($frame->offset, $frame->data);
     41
+    42   418x          return $grown;
     43             }
     44
+    45    71x      public function reset(ResetStream $frame): int
     46             {
+    47    71x          $whole = $this->finished() || ($this->reassembly instanceof Reassembly && $this->reassembly->readOffset() + $this->reassembly->buffered() === $this->finalSize);
+    48    71x          $grown = $this->account($frame->finalSize, true);
     49
+    50    67x          if (!$whole) {
+    51    62x              $this->resetCode = $frame->errorCode;
+    52    62x              $this->reassembly = null;
     53                 }
     54
+    55    67x          return $grown;
     56             }
     57
+    58   394x      public function read(): string
     59             {
+    60   394x          if (!$this->reassembly instanceof Reassembly) {
+    61    16x              $this->resetRead = null !== $this->resetCode;
     62
+    63    16x              return '';
     64                 }
     65
+    66   388x          return $this->reassembly->read();
     67             }
     68
+    69   414x      public function finished(): bool
     70             {
+    71   414x          return null !== $this->resetCode || $this->consumed() === $this->finalSize;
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
+    97   431x      public function update(): ?MaxStreamData
     98             {
+    99   431x          if (null !== $this->finalSize) {
+   100   338x              return null;
    101                 }
    102
+   103   419x          $maximum = $this->credit->advance($this->consumed(), $this->window);
    104
+   105   419x          return null === $maximum ? null : new MaxStreamData($this->id, $maximum);
    106             }
    107
+   108     2x      public function maximum(): ?MaxStreamData
    109             {
+   110     2x          return null === $this->finalSize ? new MaxStreamData($this->id, $this->credit->limit()) : null;
    111             }
    112
+   113   439x      public function consumed(): int
    114             {
+   115   439x          return $this->reassembly?->readOffset() ?? $this->highest;
    116             }
    117
+   118   377x      public function done(): bool
    119             {
+   120   377x          return $this->finished() && (null === $this->resetCode || $this->resetRead || $this->stop instanceof StopSending);
    121             }
    122
+   123   422x      private function account(int $end, bool $fin): int
    124             {
+   125   422x          if (null !== $this->finalSize && ($end > $this->finalSize || ($fin && $end !== $this->finalSize))) {
+   126     5x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer sent stream %d data or a final size of %d against the final size %d it set; close the connection.', $this->id, $end, $this->finalSize));
    127                 }
    128
+   129   422x          if ($fin && $end < $this->highest) {
+   130     4x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer set stream %d final size to %d after sending data up to %d; close the connection.', $this->id, $end, $this->highest));
    131                 }
    132
+   133   422x          if ($end > $this->credit->limit()) {
+   134     5x              throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent stream %d data up to offset %d, beyond the MAX_STREAM_DATA %d we advertised; close the connection.', $this->id, $end, $this->credit->limit()));
    135                 }
    136
+   137   421x          $grown = max(0, $end - $this->highest);
+   138   421x          $this->highest += $grown;
    139
+   140   421x          if ($fin) {
+   141   347x              $this->finalSize = $end;
    142                 }
    143
+   144   421x          return $grown;
    145             }
    146         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
