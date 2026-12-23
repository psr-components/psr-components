[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `ReceiveStream.php`

# `packages/http-client/src/Internal/Quic/Php/ReceiveStream.php`

**100.0%** of lines covered: 38 of 38.

[View on GitHub](https://github.com/psr-components/psr-components/blob/76e303ad3c690744d43aa118b004a7f7ef60522a/packages/http-client/src/Internal/Quic/Php/ReceiveStream.php) at `76e303a`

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
     29             private bool $stopped = false;
     30
+    31   380x      public function __construct(public readonly int $id, private readonly int $window)
     32             {
+    33   380x          $this->credit = new FlowCredit($window);
+    34   380x          $this->reassembly = new Reassembly($window, TransportError::FlowControlError);
     35             }
     36
+    37   350x      public function data(Stream $frame): int
     38             {
+    39   350x          $grown = $this->account($frame->offset + \strlen($frame->data), $frame->fin);
+    40   348x          $this->reassembly?->add($frame->offset, $frame->data);
     41
+    42   348x          return $grown;
     43             }
     44
+    45    52x      public function reset(ResetStream $frame): int
     46             {
+    47    52x          $finished = $this->finished();
+    48    52x          $grown = $this->account($frame->finalSize, true);
     49
+    50    49x          if (!$finished) {
+    51    46x              $this->resetCode = $frame->errorCode;
+    52    46x              $this->reassembly = null;
     53                 }
     54
+    55    49x          return $grown;
     56             }
     57
+    58   339x      public function read(): string
     59             {
+    60   339x          if (!$this->reassembly instanceof Reassembly) {
+    61    10x              $this->resetRead = null !== $this->resetCode;
     62
+    63    10x              return '';
     64                 }
     65
+    66   335x          return $this->reassembly->read();
     67             }
     68
+    69   345x      public function finished(): bool
     70             {
+    71   345x          return null !== $this->resetCode || $this->consumed() === $this->finalSize;
     72             }
     73
+    74   301x      public function resetCode(): ?int
     75             {
+    76   301x          return $this->resetCode;
     77             }
     78
+    79    43x      public function stop(int $code): StopSending
     80             {
+    81    43x          $this->stopped = true;
+    82    43x          $this->reassembly = null;
     83
+    84    43x          return new StopSending($this->id, $code);
     85             }
     86
+    87   354x      public function update(): ?MaxStreamData
     88             {
+    89   354x          if (null !== $this->finalSize) {
+    90   284x              return null;
     91                 }
     92
+    93   345x          $maximum = $this->credit->advance($this->consumed(), $this->window);
     94
+    95   345x          return null === $maximum ? null : new MaxStreamData($this->id, $maximum);
     96             }
     97
+    98     3x      public function maximum(): ?MaxStreamData
     99             {
+   100     3x          return null === $this->finalSize ? new MaxStreamData($this->id, $this->credit->limit()) : null;
    101             }
    102
+   103   359x      public function consumed(): int
    104             {
+   105   359x          return $this->reassembly?->readOffset() ?? $this->highest;
    106             }
    107
+   108   321x      public function done(): bool
    109             {
+   110   321x          return $this->finished() && (null === $this->resetCode || $this->resetRead || $this->stopped);
    111             }
    112
+   113   351x      private function account(int $end, bool $fin): int
    114             {
+   115   351x          if (null !== $this->finalSize && ($end > $this->finalSize || ($fin && $end !== $this->finalSize))) {
+   116     5x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer sent stream %d data or a final size of %d against the final size %d it set; close the connection.', $this->id, $end, $this->finalSize));
    117                 }
    118
+   119   351x          if ($fin && $end < $this->highest) {
+   120     2x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer set stream %d final size to %d after sending data up to %d; close the connection.', $this->id, $end, $this->highest));
    121                 }
    122
+   123   351x          if ($end > $this->credit->limit()) {
+   124     4x              throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent stream %d data up to offset %d, beyond the MAX_STREAM_DATA %d we advertised; close the connection.', $this->id, $end, $this->credit->limit()));
    125                 }
    126
+   127   350x          $grown = max(0, $end - $this->highest);
+   128   350x          $this->highest += $grown;
    129
+   130   350x          if ($fin) {
+   131   290x              $this->finalSize = $end;
    132                 }
    133
+   134   350x          return $grown;
    135             }
    136         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
