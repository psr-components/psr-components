[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `AckTracker.php`

# `packages/http-client/src/Internal/Quic/Php/AckTracker.php`

**100.0%** of lines covered: 57 of 57.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c382d730027afbdace70f115dc3eaf8d9b6b3a78/packages/http-client/src/Internal/Quic/Php/AckTracker.php) at `c382d73`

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
+    33   500x      public function received(int $packetNumber, bool $ackEliciting, int $now): bool
     34             {
+    35   500x          if ($packetNumber <= $this->floor || $this->contains($packetNumber)) {
+    36    12x              return false;
     37                 }
     38
+    39   500x          $largest = $this->ranges === [] ? null : $this->ranges[0][1];
+    40   500x          $outOfOrder = null !== $largest && $packetNumber !== $largest + 1;
     41
+    42   500x          $this->insert($packetNumber);
+    43   500x          $this->unreported = true;
     44
+    45   500x          if (null === $largest || $packetNumber > $largest) {
+    46   500x              $this->largestTime = $now;
     47                 }
     48
+    49   500x          if ($ackEliciting) {
+    50   496x              $this->largestEliciting = max($this->largestEliciting, $packetNumber);
+    51   496x              ++$this->pending;
+    52   496x              $this->firstPendingTime ??= $now;
     53
+    54   496x              if ($outOfOrder || $this->pending >= 2) {
+    55   354x                  $this->immediateAt ??= $now;
     56                     }
     57                 }
     58
+    59   500x          return true;
     60             }
     61
+    62   487x      public function frame(int $now, int $ackDelayExponent): ?Ack
     63             {
+    64   487x          if ([] === $this->ranges) {
+    65     2x              return null;
     66                 }
     67
+    68   486x          $micros = intdiv(max(0, $now - $this->largestTime), 1000);
     69
+    70   486x          return new Ack($this->ranges[0][1], $micros >> $ackDelayExponent, $this->ranges);
     71             }
     72
+    73   510x      public function due(int $maxAckDelayNs): ?int
     74             {
+    75   510x          if (null === $this->firstPendingTime) {
+    76   506x              return null;
     77                 }
     78
+    79   476x          return $this->immediateAt ?? $this->firstPendingTime + $maxAckDelayNs;
     80             }
     81
+    82   505x      public function unreported(int $now, int $maxAckDelayNs): bool
     83             {
+    84   505x          return $this->unreported && ($this->largestEliciting <= $this->floor || $now - $this->largestTime <= $maxAckDelayNs);
     85             }
     86
+    87   475x      public function sent(): void
     88             {
+    89   475x          $this->unreported = false;
+    90   475x          $this->pending = 0;
+    91   475x          $this->firstPendingTime = null;
+    92   475x          $this->immediateAt = null;
     93             }
     94
+    95   395x      public function acknowledged(int $largestAckedOfOurAck): void
     96             {
+    97   395x          $this->floor = max($this->floor, $largestAckedOfOurAck);
+    98   395x          $kept = [];
+    99   395x          foreach ($this->ranges as [$low, $high]) {
+   100   395x              if ($high <= $this->floor) {
+   101    15x                  break;
    102                     }
+   103   395x              $kept[] = [max($low, $this->floor + 1), $high];
    104                 }
+   105   395x          $this->ranges = $kept;
    106             }
    107
+   108   500x      private function contains(int $packetNumber): bool
    109             {
+   110   500x          foreach ($this->ranges as [$low, $high]) {
+   111   438x              if ($packetNumber > $high) {
+   112   435x                  return false;
    113                     }
+   114    20x              if ($packetNumber >= $low) {
+   115    10x                  return true;
    116                     }
    117                 }
    118
+   119   500x          return false;
    120             }
    121
+   122   500x      private function insert(int $packetNumber): void
    123             {
+   124   500x          $index = 0;
+   125   500x          $count = \count($this->ranges);
+   126   500x          while ($index < $count && $this->ranges[$index][0] > $packetNumber) {
+   127    14x              ++$index;
    128                 }
    129
+   130   500x          $joinsAbove = $index > 0 && $this->ranges[$index - 1][0] === $packetNumber + 1;
+   131   500x          $joinsBelow = $index < $count && $this->ranges[$index][1] === $packetNumber - 1;
    132
+   133   500x          if ($joinsAbove && $joinsBelow) {
+   134     7x              $this->ranges[$index - 1] = [$this->ranges[$index][0], $this->ranges[$index - 1][1]];
+   135     7x              array_splice($this->ranges, $index, 1);
+   136   500x          } elseif ($joinsAbove) {
+   137     9x              $this->ranges[$index - 1] = [$packetNumber, $this->ranges[$index - 1][1]];
+   138   500x          } elseif ($joinsBelow) {
+   139   428x              $this->ranges[$index] = [$this->ranges[$index][0], $packetNumber];
    140                 } else {
+   141   500x              array_splice($this->ranges, $index, 0, [[$packetNumber, $packetNumber]]);
    142                 }
    143
+   144   500x          while (\count($this->ranges) > self::MAX_RANGES) {
+   145     4x              $dropped = array_pop($this->ranges);
+   146     4x              $this->floor = max($this->floor, $dropped[1]);
    147                 }
    148             }
    149         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
