[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `AckTracker.php`

# `packages/http-client/src/Internal/Quic/Php/AckTracker.php`

**100.0%** of lines covered: 57 of 57.

[View on GitHub](https://github.com/psr-components/psr-components/blob/f85633d4613a862d462449357137e9d9d8c6650d/packages/http-client/src/Internal/Quic/Php/AckTracker.php) at `f85633d`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-23 | no change | 100.0% | [#62 fix\(http-client\): tighten QUIC stream resets, probes and ACKs, and the TLS suite list](https://github.com/psr-components/psr-components/pull/62) |
| 2026-12-22 | no change | 100.0% | [#59 feat: run the PHP QUIC client in the QUIC Interop Runner](https://github.com/psr-components/psr-components/pull/59) |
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
      7         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
      8
      9         /**
     10          * @internal
     11          */
     12         final class AckTracker
     13         {
     14             public const int MAX_RANGES = 64;
     15
     16             /** @var list<array{int, int}> */
     17             private array $ranges = [];
     18
     19             private int $floor = -1;
     20
     21             private int $largestTime = 0;
     22
     23             private int $pending = 0;
     24
     25             private ?int $firstPendingTime = null;
     26
     27             private ?int $immediateAt = null;
     28
     29             private bool $unreported = false;
     30
     31             private int $largestEliciting = -1;
     32
+    33   552x      public function received(int $packetNumber, bool $ackEliciting, int $now): bool
     34             {
+    35   552x          if ($packetNumber <= $this->floor || $this->contains($packetNumber)) {
+    36    12x              return false;
     37                 }
     38
+    39   552x          $largest = $this->ranges === [] ? null : $this->ranges[0][1];
+    40   552x          $outOfOrder = null !== $largest && $packetNumber !== $largest + 1;
     41
+    42   552x          $this->insert($packetNumber);
+    43   552x          $this->unreported = true;
     44
+    45   552x          if (null === $largest || $packetNumber > $largest) {
+    46   552x              $this->largestTime = $now;
     47                 }
     48
+    49   552x          if ($ackEliciting) {
+    50   548x              $this->largestEliciting = max($this->largestEliciting, $packetNumber);
+    51   548x              ++$this->pending;
+    52   548x              $this->firstPendingTime ??= $now;
     53
+    54   548x              if ($outOfOrder || $this->pending >= 2) {
+    55   394x                  $this->immediateAt ??= $now;
     56                     }
     57                 }
     58
+    59   552x          return true;
     60             }
     61
+    62   539x      public function frame(int $now, int $ackDelayExponent): ?Ack
     63             {
+    64   539x          if ([] === $this->ranges) {
+    65     2x              return null;
     66                 }
     67
+    68   538x          $micros = intdiv(max(0, $now - $this->largestTime), 1000);
     69
+    70   538x          return new Ack($this->ranges[0][1], $micros >> $ackDelayExponent, $this->ranges);
     71             }
     72
+    73   572x      public function due(int $maxAckDelayNs): ?int
     74             {
+    75   572x          if (null === $this->firstPendingTime) {
+    76   568x              return null;
     77                 }
     78
+    79   528x          return $this->immediateAt ?? $this->firstPendingTime + $maxAckDelayNs;
     80             }
     81
+    82   567x      public function unreported(int $now, int $maxAckDelayNs): bool
     83             {
+    84   567x          return $this->unreported && ($this->largestEliciting <= $this->floor || $now - $this->largestTime <= $maxAckDelayNs);
     85             }
     86
+    87   527x      public function sent(): void
     88             {
+    89   527x          $this->unreported = false;
+    90   527x          $this->pending = 0;
+    91   527x          $this->firstPendingTime = null;
+    92   527x          $this->immediateAt = null;
     93             }
     94
+    95   439x      public function acknowledged(int $largestAckedOfOurAck): void
     96             {
+    97   439x          $this->floor = max($this->floor, $largestAckedOfOurAck);
+    98   439x          $kept = [];
+    99   439x          foreach ($this->ranges as [$low, $high]) {
+   100   439x              if ($high <= $this->floor) {
+   101    18x                  break;
    102                     }
+   103   439x              $kept[] = [max($low, $this->floor + 1), $high];
    104                 }
+   105   439x          $this->ranges = $kept;
    106             }
    107
+   108   552x      private function contains(int $packetNumber): bool
    109             {
+   110   552x          foreach ($this->ranges as [$low, $high]) {
+   111   485x              if ($packetNumber > $high) {
+   112   482x                  return false;
    113                     }
+   114    20x              if ($packetNumber >= $low) {
+   115    10x                  return true;
    116                     }
    117                 }
    118
+   119   552x          return false;
    120             }
    121
+   122   552x      private function insert(int $packetNumber): void
    123             {
+   124   552x          $index = 0;
+   125   552x          $count = \count($this->ranges);
+   126   552x          while ($index < $count && $this->ranges[$index][0] > $packetNumber) {
+   127    13x              ++$index;
    128                 }
    129
+   130   552x          $joinsAbove = $index > 0 && $this->ranges[$index - 1][0] === $packetNumber + 1;
+   131   552x          $joinsBelow = $index < $count && $this->ranges[$index][1] === $packetNumber - 1;
    132
+   133   552x          if ($joinsAbove && $joinsBelow) {
+   134     7x              $this->ranges[$index - 1] = [$this->ranges[$index][0], $this->ranges[$index - 1][1]];
+   135     7x              array_splice($this->ranges, $index, 1);
+   136   552x          } elseif ($joinsAbove) {
+   137     8x              $this->ranges[$index - 1] = [$packetNumber, $this->ranges[$index - 1][1]];
+   138   552x          } elseif ($joinsBelow) {
+   139   475x              $this->ranges[$index] = [$this->ranges[$index][0], $packetNumber];
    140                 } else {
+   141   552x              array_splice($this->ranges, $index, 0, [[$packetNumber, $packetNumber]]);
    142                 }
    143
+   144   552x          while (\count($this->ranges) > self::MAX_RANGES) {
+   145     4x              $dropped = array_pop($this->ranges);
+   146     4x              $this->floor = max($this->floor, $dropped[1]);
    147                 }
    148             }
    149         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
