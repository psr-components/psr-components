[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `AckTracker.php`

# `packages/http-client/src/Internal/Quic/Php/AckTracker.php`

**100.0%** of lines covered: 57 of 57.

[View on GitHub](https://github.com/psr-components/psr-components/blob/393411d837da80d38563b9da83da764e48798f13/packages/http-client/src/Internal/Quic/Php/AckTracker.php) at `393411d`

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
+    33   594x      public function received(int $packetNumber, bool $ackEliciting, int $now): bool
     34             {
+    35   594x          if ($packetNumber <= $this->floor || $this->contains($packetNumber)) {
+    36    15x              return false;
     37                 }
     38
+    39   594x          $largest = $this->ranges === [] ? null : $this->ranges[0][1];
+    40   594x          $outOfOrder = null !== $largest && $packetNumber !== $largest + 1;
     41
+    42   594x          $this->insert($packetNumber);
+    43   594x          $this->unreported = true;
     44
+    45   594x          if (null === $largest || $packetNumber > $largest) {
+    46   594x              $this->largestTime = $now;
     47                 }
     48
+    49   594x          if ($ackEliciting) {
+    50   590x              $this->largestEliciting = max($this->largestEliciting, $packetNumber);
+    51   590x              ++$this->pending;
+    52   590x              $this->firstPendingTime ??= $now;
     53
+    54   590x              if ($outOfOrder || $this->pending >= 2) {
+    55   422x                  $this->immediateAt ??= $now;
     56                     }
     57                 }
     58
+    59   594x          return true;
     60             }
     61
+    62   581x      public function frame(int $now, int $ackDelayExponent): ?Ack
     63             {
+    64   581x          if ([] === $this->ranges) {
+    65     2x              return null;
     66                 }
     67
+    68   580x          $micros = intdiv(max(0, $now - $this->largestTime), 1000);
     69
+    70   580x          return new Ack($this->ranges[0][1], $micros >> $ackDelayExponent, $this->ranges);
     71             }
     72
+    73   614x      public function due(int $maxAckDelayNs): ?int
     74             {
+    75   614x          if (null === $this->firstPendingTime) {
+    76   610x              return null;
     77                 }
     78
+    79   570x          return $this->immediateAt ?? $this->firstPendingTime + $maxAckDelayNs;
     80             }
     81
+    82   609x      public function unreported(int $now, int $maxAckDelayNs): bool
     83             {
+    84   609x          return $this->unreported && ($this->largestEliciting <= $this->floor || $now - $this->largestTime <= $maxAckDelayNs);
     85             }
     86
+    87   569x      public function sent(): void
     88             {
+    89   569x          $this->unreported = false;
+    90   569x          $this->pending = 0;
+    91   569x          $this->firstPendingTime = null;
+    92   569x          $this->immediateAt = null;
     93             }
     94
+    95   472x      public function acknowledged(int $largestAckedOfOurAck): void
     96             {
+    97   472x          $this->floor = max($this->floor, $largestAckedOfOurAck);
+    98   472x          $kept = [];
+    99   472x          foreach ($this->ranges as [$low, $high]) {
+   100   472x              if ($high <= $this->floor) {
+   101    19x                  break;
    102                     }
+   103   472x              $kept[] = [max($low, $this->floor + 1), $high];
    104                 }
+   105   472x          $this->ranges = $kept;
    106             }
    107
+   108   594x      private function contains(int $packetNumber): bool
    109             {
+   110   594x          foreach ($this->ranges as [$low, $high]) {
+   111   518x              if ($packetNumber > $high) {
+   112   515x                  return false;
    113                     }
+   114    23x              if ($packetNumber >= $low) {
+   115    13x                  return true;
    116                     }
    117                 }
    118
+   119   594x          return false;
    120             }
    121
+   122   594x      private function insert(int $packetNumber): void
    123             {
+   124   594x          $index = 0;
+   125   594x          $count = \count($this->ranges);
+   126   594x          while ($index < $count && $this->ranges[$index][0] > $packetNumber) {
+   127    14x              ++$index;
    128                 }
    129
+   130   594x          $joinsAbove = $index > 0 && $this->ranges[$index - 1][0] === $packetNumber + 1;
+   131   594x          $joinsBelow = $index < $count && $this->ranges[$index][1] === $packetNumber - 1;
    132
+   133   594x          if ($joinsAbove && $joinsBelow) {
+   134     8x              $this->ranges[$index - 1] = [$this->ranges[$index][0], $this->ranges[$index - 1][1]];
+   135     8x              array_splice($this->ranges, $index, 1);
+   136   594x          } elseif ($joinsAbove) {
+   137     9x              $this->ranges[$index - 1] = [$packetNumber, $this->ranges[$index - 1][1]];
+   138   594x          } elseif ($joinsBelow) {
+   139   508x              $this->ranges[$index] = [$this->ranges[$index][0], $packetNumber];
    140                 } else {
+   141   594x              array_splice($this->ranges, $index, 0, [[$packetNumber, $packetNumber]]);
    142                 }
    143
+   144   594x          while (\count($this->ranges) > self::MAX_RANGES) {
+   145     4x              $dropped = array_pop($this->ranges);
+   146     4x              $this->floor = max($this->floor, $dropped[1]);
    147                 }
    148             }
    149         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
