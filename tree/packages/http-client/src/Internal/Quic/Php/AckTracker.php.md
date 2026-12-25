[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `AckTracker.php`

# `packages/http-client/src/Internal/Quic/Php/AckTracker.php`

**100.0%** of lines covered: 57 of 57.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2eb68e9b9c43112d92e7980a9a4b101f58d00f8c/packages/http-client/src/Internal/Quic/Php/AckTracker.php) at `2eb68e9`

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
+    33   577x      public function received(int $packetNumber, bool $ackEliciting, int $now): bool
     34             {
+    35   577x          if ($packetNumber <= $this->floor || $this->contains($packetNumber)) {
+    36    15x              return false;
     37                 }
     38
+    39   577x          $largest = $this->ranges === [] ? null : $this->ranges[0][1];
+    40   577x          $outOfOrder = null !== $largest && $packetNumber !== $largest + 1;
     41
+    42   577x          $this->insert($packetNumber);
+    43   577x          $this->unreported = true;
     44
+    45   577x          if (null === $largest || $packetNumber > $largest) {
+    46   577x              $this->largestTime = $now;
     47                 }
     48
+    49   577x          if ($ackEliciting) {
+    50   573x              $this->largestEliciting = max($this->largestEliciting, $packetNumber);
+    51   573x              ++$this->pending;
+    52   573x              $this->firstPendingTime ??= $now;
     53
+    54   573x              if ($outOfOrder || $this->pending >= 2) {
+    55   407x                  $this->immediateAt ??= $now;
     56                     }
     57                 }
     58
+    59   577x          return true;
     60             }
     61
+    62   564x      public function frame(int $now, int $ackDelayExponent): ?Ack
     63             {
+    64   564x          if ([] === $this->ranges) {
+    65     2x              return null;
     66                 }
     67
+    68   563x          $micros = intdiv(max(0, $now - $this->largestTime), 1000);
     69
+    70   563x          return new Ack($this->ranges[0][1], $micros >> $ackDelayExponent, $this->ranges);
     71             }
     72
+    73   597x      public function due(int $maxAckDelayNs): ?int
     74             {
+    75   597x          if (null === $this->firstPendingTime) {
+    76   593x              return null;
     77                 }
     78
+    79   553x          return $this->immediateAt ?? $this->firstPendingTime + $maxAckDelayNs;
     80             }
     81
+    82   592x      public function unreported(int $now, int $maxAckDelayNs): bool
     83             {
+    84   592x          return $this->unreported && ($this->largestEliciting <= $this->floor || $now - $this->largestTime <= $maxAckDelayNs);
     85             }
     86
+    87   552x      public function sent(): void
     88             {
+    89   552x          $this->unreported = false;
+    90   552x          $this->pending = 0;
+    91   552x          $this->firstPendingTime = null;
+    92   552x          $this->immediateAt = null;
     93             }
     94
+    95   456x      public function acknowledged(int $largestAckedOfOurAck): void
     96             {
+    97   456x          $this->floor = max($this->floor, $largestAckedOfOurAck);
+    98   456x          $kept = [];
+    99   456x          foreach ($this->ranges as [$low, $high]) {
+   100   456x              if ($high <= $this->floor) {
+   101    19x                  break;
    102                     }
+   103   456x              $kept[] = [max($low, $this->floor + 1), $high];
    104                 }
+   105   456x          $this->ranges = $kept;
    106             }
    107
+   108   577x      private function contains(int $packetNumber): bool
    109             {
+   110   577x          foreach ($this->ranges as [$low, $high]) {
+   111   502x              if ($packetNumber > $high) {
+   112   499x                  return false;
    113                     }
+   114    23x              if ($packetNumber >= $low) {
+   115    13x                  return true;
    116                     }
    117                 }
    118
+   119   577x          return false;
    120             }
    121
+   122   577x      private function insert(int $packetNumber): void
    123             {
+   124   577x          $index = 0;
+   125   577x          $count = \count($this->ranges);
+   126   577x          while ($index < $count && $this->ranges[$index][0] > $packetNumber) {
+   127    14x              ++$index;
    128                 }
    129
+   130   577x          $joinsAbove = $index > 0 && $this->ranges[$index - 1][0] === $packetNumber + 1;
+   131   577x          $joinsBelow = $index < $count && $this->ranges[$index][1] === $packetNumber - 1;
    132
+   133   577x          if ($joinsAbove && $joinsBelow) {
+   134     8x              $this->ranges[$index - 1] = [$this->ranges[$index][0], $this->ranges[$index - 1][1]];
+   135     8x              array_splice($this->ranges, $index, 1);
+   136   577x          } elseif ($joinsAbove) {
+   137     9x              $this->ranges[$index - 1] = [$packetNumber, $this->ranges[$index - 1][1]];
+   138   577x          } elseif ($joinsBelow) {
+   139   492x              $this->ranges[$index] = [$this->ranges[$index][0], $packetNumber];
    140                 } else {
+   141   577x              array_splice($this->ranges, $index, 0, [[$packetNumber, $packetNumber]]);
    142                 }
    143
+   144   577x          while (\count($this->ranges) > self::MAX_RANGES) {
+   145     4x              $dropped = array_pop($this->ranges);
+   146     4x              $this->floor = max($this->floor, $dropped[1]);
    147                 }
    148             }
    149         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
