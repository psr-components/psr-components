[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `AckTracker.php`

# `packages/http-client/src/Internal/Quic/Php/AckTracker.php`

**100.0%** of lines covered: 57 of 57.

[View on GitHub](https://github.com/psr-components/psr-components/blob/059ac6ad5a14e9143b5795dfb7037588ab3083d5/packages/http-client/src/Internal/Quic/Php/AckTracker.php) at `059ac6a`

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
+    33   529x      public function received(int $packetNumber, bool $ackEliciting, int $now): bool
     34             {
+    35   529x          if ($packetNumber <= $this->floor || $this->contains($packetNumber)) {
+    36    12x              return false;
     37                 }
     38
+    39   529x          $largest = $this->ranges === [] ? null : $this->ranges[0][1];
+    40   529x          $outOfOrder = null !== $largest && $packetNumber !== $largest + 1;
     41
+    42   529x          $this->insert($packetNumber);
+    43   529x          $this->unreported = true;
     44
+    45   529x          if (null === $largest || $packetNumber > $largest) {
+    46   529x              $this->largestTime = $now;
     47                 }
     48
+    49   529x          if ($ackEliciting) {
+    50   525x              $this->largestEliciting = max($this->largestEliciting, $packetNumber);
+    51   525x              ++$this->pending;
+    52   525x              $this->firstPendingTime ??= $now;
     53
+    54   525x              if ($outOfOrder || $this->pending >= 2) {
+    55   374x                  $this->immediateAt ??= $now;
     56                     }
     57                 }
     58
+    59   529x          return true;
     60             }
     61
+    62   516x      public function frame(int $now, int $ackDelayExponent): ?Ack
     63             {
+    64   516x          if ([] === $this->ranges) {
+    65     2x              return null;
     66                 }
     67
+    68   515x          $micros = intdiv(max(0, $now - $this->largestTime), 1000);
     69
+    70   515x          return new Ack($this->ranges[0][1], $micros >> $ackDelayExponent, $this->ranges);
     71             }
     72
+    73   549x      public function due(int $maxAckDelayNs): ?int
     74             {
+    75   549x          if (null === $this->firstPendingTime) {
+    76   545x              return null;
     77                 }
     78
+    79   505x          return $this->immediateAt ?? $this->firstPendingTime + $maxAckDelayNs;
     80             }
     81
+    82   544x      public function unreported(int $now, int $maxAckDelayNs): bool
     83             {
+    84   544x          return $this->unreported && ($this->largestEliciting <= $this->floor || $now - $this->largestTime <= $maxAckDelayNs);
     85             }
     86
+    87   504x      public function sent(): void
     88             {
+    89   504x          $this->unreported = false;
+    90   504x          $this->pending = 0;
+    91   504x          $this->firstPendingTime = null;
+    92   504x          $this->immediateAt = null;
     93             }
     94
+    95   420x      public function acknowledged(int $largestAckedOfOurAck): void
     96             {
+    97   420x          $this->floor = max($this->floor, $largestAckedOfOurAck);
+    98   420x          $kept = [];
+    99   420x          foreach ($this->ranges as [$low, $high]) {
+   100   420x              if ($high <= $this->floor) {
+   101    18x                  break;
    102                     }
+   103   420x              $kept[] = [max($low, $this->floor + 1), $high];
    104                 }
+   105   420x          $this->ranges = $kept;
    106             }
    107
+   108   529x      private function contains(int $packetNumber): bool
    109             {
+   110   529x          foreach ($this->ranges as [$low, $high]) {
+   111   462x              if ($packetNumber > $high) {
+   112   459x                  return false;
    113                     }
+   114    20x              if ($packetNumber >= $low) {
+   115    10x                  return true;
    116                     }
    117                 }
    118
+   119   529x          return false;
    120             }
    121
+   122   529x      private function insert(int $packetNumber): void
    123             {
+   124   529x          $index = 0;
+   125   529x          $count = \count($this->ranges);
+   126   529x          while ($index < $count && $this->ranges[$index][0] > $packetNumber) {
+   127    13x              ++$index;
    128                 }
    129
+   130   529x          $joinsAbove = $index > 0 && $this->ranges[$index - 1][0] === $packetNumber + 1;
+   131   529x          $joinsBelow = $index < $count && $this->ranges[$index][1] === $packetNumber - 1;
    132
+   133   529x          if ($joinsAbove && $joinsBelow) {
+   134     7x              $this->ranges[$index - 1] = [$this->ranges[$index][0], $this->ranges[$index - 1][1]];
+   135     7x              array_splice($this->ranges, $index, 1);
+   136   529x          } elseif ($joinsAbove) {
+   137     8x              $this->ranges[$index - 1] = [$packetNumber, $this->ranges[$index - 1][1]];
+   138   529x          } elseif ($joinsBelow) {
+   139   452x              $this->ranges[$index] = [$this->ranges[$index][0], $packetNumber];
    140                 } else {
+   141   529x              array_splice($this->ranges, $index, 0, [[$packetNumber, $packetNumber]]);
    142                 }
    143
+   144   529x          while (\count($this->ranges) > self::MAX_RANGES) {
+   145     4x              $dropped = array_pop($this->ranges);
+   146     4x              $this->floor = max($this->floor, $dropped[1]);
    147                 }
    148             }
    149         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
