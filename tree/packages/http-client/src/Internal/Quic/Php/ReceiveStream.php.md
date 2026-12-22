[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `ReceiveStream.php`

# `packages/http-client/src/Internal/Quic/Php/ReceiveStream.php`

**100.0%** of lines covered: 38 of 38.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/http-client/src/Internal/Quic/Php/ReceiveStream.php) at `ec97527`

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
+    31   327x      public function __construct(public readonly int $id, private readonly int $window)
     32             {
+    33   327x          $this->credit = new FlowCredit($window);
+    34   327x          $this->reassembly = new Reassembly($window, TransportError::FlowControlError);
     35             }
     36
+    37   299x      public function data(Stream $frame): int
     38             {
+    39   299x          $grown = $this->account($frame->offset + \strlen($frame->data), $frame->fin);
+    40   297x          $this->reassembly?->add($frame->offset, $frame->data);
     41
+    42   297x          return $grown;
     43             }
     44
+    45    40x      public function reset(ResetStream $frame): int
     46             {
+    47    40x          $finished = $this->finished();
+    48    40x          $grown = $this->account($frame->finalSize, true);
     49
+    50    37x          if (!$finished) {
+    51    36x              $this->resetCode = $frame->errorCode;
+    52    36x              $this->reassembly = null;
     53                 }
     54
+    55    37x          return $grown;
     56             }
     57
+    58   285x      public function read(): string
     59             {
+    60   285x          if (!$this->reassembly instanceof Reassembly) {
+    61     7x              $this->resetRead = null !== $this->resetCode;
     62
+    63     7x              return '';
     64                 }
     65
+    66   281x          return $this->reassembly->read();
     67             }
     68
+    69   291x      public function finished(): bool
     70             {
+    71   291x          return null !== $this->resetCode || $this->consumed() === $this->finalSize;
     72             }
     73
+    74   248x      public function resetCode(): ?int
     75             {
+    76   248x          return $this->resetCode;
     77             }
     78
+    79    34x      public function stop(int $code): StopSending
     80             {
+    81    34x          $this->stopped = true;
+    82    34x          $this->reassembly = null;
     83
+    84    34x          return new StopSending($this->id, $code);
     85             }
     86
+    87   301x      public function update(): ?MaxStreamData
     88             {
+    89   301x          if (null !== $this->finalSize) {
+    90   235x              return null;
     91                 }
     92
+    93   293x          $maximum = $this->credit->advance($this->consumed(), $this->window);
     94
+    95   293x          return null === $maximum ? null : new MaxStreamData($this->id, $maximum);
     96             }
     97
+    98     2x      public function maximum(): ?MaxStreamData
     99             {
+   100     2x          return null === $this->finalSize ? new MaxStreamData($this->id, $this->credit->limit()) : null;
    101             }
    102
+   103   306x      public function consumed(): int
    104             {
+   105   306x          return $this->reassembly?->readOffset() ?? $this->highest;
    106             }
    107
+   108   277x      public function done(): bool
    109             {
+   110   277x          return $this->finished() && (null === $this->resetCode || $this->resetRead || $this->stopped);
    111             }
    112
+   113   300x      private function account(int $end, bool $fin): int
    114             {
+   115   300x          if (null !== $this->finalSize && ($end > $this->finalSize || ($fin && $end !== $this->finalSize))) {
+   116     5x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer sent stream %d data or a final size of %d against the final size %d it set; close the connection.', $this->id, $end, $this->finalSize));
    117                 }
    118
+   119   300x          if ($fin && $end < $this->highest) {
+   120     2x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer set stream %d final size to %d after sending data up to %d; close the connection.', $this->id, $end, $this->highest));
    121                 }
    122
+   123   300x          if ($end > $this->credit->limit()) {
+   124     4x              throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent stream %d data up to offset %d, beyond the MAX_STREAM_DATA %d we advertised; close the connection.', $this->id, $end, $this->credit->limit()));
    125                 }
    126
+   127   299x          $grown = max(0, $end - $this->highest);
+   128   299x          $this->highest += $grown;
    129
+   130   299x          if ($fin) {
+   131   241x              $this->finalSize = $end;
    132                 }
    133
+   134   299x          return $grown;
    135             }
    136         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
