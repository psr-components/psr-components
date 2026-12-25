[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `ReceiveStream.php`

# `packages/http-client/src/Internal/Quic/Php/ReceiveStream.php`

**100.0%** of lines covered: 42 of 42.

[View on GitHub](https://github.com/psr-components/psr-components/blob/01e106bcd634cb750b5b3bd62604ba6210bdccf6/packages/http-client/src/Internal/Quic/Php/ReceiveStream.php) at `01e106b`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    31   472x      public function __construct(public readonly int $id, private readonly int $window)
     32             {
+    33   472x          $this->credit = new FlowCredit($window);
+    34   472x          $this->reassembly = new Reassembly($window, TransportError::FlowControlError);
     35             }
     36
+    37   429x      public function data(Stream $frame): int
     38             {
+    39   429x          $grown = $this->account($frame->offset + \strlen($frame->data), $frame->fin);
+    40   427x          $this->reassembly?->add($frame->offset, $frame->data);
     41
+    42   427x          return $grown;
     43             }
     44
+    45    79x      public function reset(ResetStream $frame): int
     46             {
+    47    79x          $whole = $this->finished() || ($this->reassembly instanceof Reassembly && $this->reassembly->readOffset() + $this->reassembly->buffered() === $this->finalSize);
+    48    79x          $grown = $this->account($frame->finalSize, true);
     49
+    50    75x          if (!$whole) {
+    51    70x              $this->resetCode = $frame->errorCode;
+    52    70x              $this->reassembly = null;
     53                 }
     54
+    55    75x          return $grown;
     56             }
     57
+    58   403x      public function read(): string
     59             {
+    60   403x          if (!$this->reassembly instanceof Reassembly) {
+    61    19x              $this->resetRead = null !== $this->resetCode;
     62
+    63    19x              return '';
     64                 }
     65
+    66   397x          return $this->reassembly->read();
     67             }
     68
+    69   423x      public function finished(): bool
     70             {
+    71   423x          return null !== $this->resetCode || $this->consumed() === $this->finalSize;
     72             }
     73
+    74   355x      public function resetCode(): ?int
     75             {
+    76   355x          return $this->resetCode;
     77             }
     78
+    79    19x      public function resetFinalSize(): ?int
     80             {
+    81    19x          return null === $this->resetCode ? null : $this->finalSize;
     82             }
     83
+    84    66x      public function stop(int $code): ?StopSending
     85             {
+    86    66x          $this->reassembly = null;
     87
+    88    66x          if ($this->stop instanceof StopSending) {
+    89     3x              return null;
     90                 }
     91
+    92    66x          $this->stop = new StopSending($this->id, $code);
     93
+    94    66x          return null === $this->resetCode ? $this->stop : null;
     95             }
     96
+    97    11x      public function lostStop(): ?StopSending
     98             {
+    99    11x          return $this->finished() ? null : $this->stop;
    100             }
    101
+   102   440x      public function update(): ?MaxStreamData
    103             {
+   104   440x          if (null !== $this->finalSize) {
+   105   347x              return null;
    106                 }
    107
+   108   428x          $maximum = $this->credit->advance($this->consumed(), $this->window);
    109
+   110   428x          return null === $maximum ? null : new MaxStreamData($this->id, $maximum);
    111             }
    112
+   113     2x      public function maximum(): ?MaxStreamData
    114             {
+   115     2x          return null === $this->finalSize ? new MaxStreamData($this->id, $this->credit->limit()) : null;
    116             }
    117
+   118   448x      public function consumed(): int
    119             {
+   120   448x          return $this->reassembly?->readOffset() ?? $this->highest;
    121             }
    122
+   123   385x      public function done(): bool
    124             {
+   125   385x          return $this->finished() && (null === $this->resetCode || $this->resetRead || $this->stop instanceof StopSending);
    126             }
    127
+   128   431x      private function account(int $end, bool $fin): int
    129             {
+   130   431x          if (null !== $this->finalSize && ($end > $this->finalSize || ($fin && $end !== $this->finalSize))) {
+   131     8x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer sent stream %d data or a final size of %d against the final size %d it set; close the connection.', $this->id, $end, $this->finalSize));
    132                 }
    133
+   134   431x          if ($fin && $end < $this->highest) {
+   135     4x              throw new ProtocolError(TransportError::FinalSizeError, \sprintf('The peer set stream %d final size to %d after sending data up to %d; close the connection.', $this->id, $end, $this->highest));
    136                 }
    137
+   138   431x          if ($end > $this->credit->limit()) {
+   139     5x              throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent stream %d data up to offset %d, beyond the MAX_STREAM_DATA %d we advertised; close the connection.', $this->id, $end, $this->credit->limit()));
    140                 }
    141
+   142   430x          $grown = max(0, $end - $this->highest);
+   143   430x          $this->highest += $grown;
    144
+   145   430x          if ($fin) {
+   146   356x              $this->finalSize = $end;
    147                 }
    148
+   149   430x          return $grown;
    150             }
    151         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
