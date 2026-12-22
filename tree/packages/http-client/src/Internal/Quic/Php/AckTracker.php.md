[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `AckTracker.php`

# `packages/http-client/src/Internal/Quic/Php/AckTracker.php`

**100.0%** of lines covered: 53 of 53.

[View on GitHub](https://github.com/psr-components/psr-components/blob/41f66074262d33cb4528052ed64af98d2387a96e/packages/http-client/src/Internal/Quic/Php/AckTracker.php) at `41f6607`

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
+    29   447x      public function received(int $packetNumber, bool $ackEliciting, int $now): bool
     30             {
+    31   447x          if ($packetNumber <= $this->floor || $this->contains($packetNumber)) {
+    32    12x              return false;
     33                 }
     34
+    35   447x          $largest = $this->ranges === [] ? null : $this->ranges[0][1];
+    36   447x          $outOfOrder = null !== $largest && $packetNumber !== $largest + 1;
     37
+    38   447x          $this->insert($packetNumber);
     39
+    40   447x          if (null === $largest || $packetNumber > $largest) {
+    41   447x              $this->largestTime = $now;
     42                 }
     43
+    44   447x          if ($ackEliciting) {
+    45   444x              ++$this->pending;
+    46   444x              $this->firstPendingTime ??= $now;
     47
+    48   444x              if ($outOfOrder || $this->pending >= 2) {
+    49   317x                  $this->immediateAt ??= $now;
     50                     }
     51                 }
     52
+    53   447x          return true;
     54             }
     55
+    56   436x      public function frame(int $now, int $ackDelayExponent): ?Ack
     57             {
+    58   436x          if ([] === $this->ranges) {
+    59     2x              return null;
     60                 }
     61
+    62   435x          $micros = intdiv(max(0, $now - $this->largestTime), 1000);
     63
+    64   435x          return new Ack($this->ranges[0][1], $micros >> $ackDelayExponent, $this->ranges);
     65             }
     66
+    67   459x      public function due(int $maxAckDelayNs): ?int
     68             {
+    69   459x          if (null === $this->firstPendingTime) {
+    70   455x              return null;
     71                 }
     72
+    73   425x          return $this->immediateAt ?? $this->firstPendingTime + $maxAckDelayNs;
     74             }
     75
+    76   423x      public function sent(): void
     77             {
+    78   423x          $this->pending = 0;
+    79   423x          $this->firstPendingTime = null;
+    80   423x          $this->immediateAt = null;
     81             }
     82
+    83   356x      public function acknowledged(int $largestAckedOfOurAck): void
     84             {
+    85   356x          $this->floor = max($this->floor, $largestAckedOfOurAck);
+    86   356x          $kept = [];
+    87   356x          foreach ($this->ranges as [$low, $high]) {
+    88   356x              if ($high <= $this->floor) {
+    89    11x                  break;
     90                     }
+    91   356x              $kept[] = [max($low, $this->floor + 1), $high];
     92                 }
+    93   356x          $this->ranges = $kept;
     94             }
     95
+    96   447x      private function contains(int $packetNumber): bool
     97             {
+    98   447x          foreach ($this->ranges as [$low, $high]) {
+    99   393x              if ($packetNumber > $high) {
+   100   390x                  return false;
    101                     }
+   102    20x              if ($packetNumber >= $low) {
+   103    10x                  return true;
    104                     }
    105                 }
    106
+   107   447x          return false;
    108             }
    109
+   110   447x      private function insert(int $packetNumber): void
    111             {
+   112   447x          $index = 0;
+   113   447x          $count = \count($this->ranges);
+   114   447x          while ($index < $count && $this->ranges[$index][0] > $packetNumber) {
+   115    13x              ++$index;
    116                 }
    117
+   118   447x          $joinsAbove = $index > 0 && $this->ranges[$index - 1][0] === $packetNumber + 1;
+   119   447x          $joinsBelow = $index < $count && $this->ranges[$index][1] === $packetNumber - 1;
    120
+   121   447x          if ($joinsAbove && $joinsBelow) {
+   122     7x              $this->ranges[$index - 1] = [$this->ranges[$index][0], $this->ranges[$index - 1][1]];
+   123     7x              array_splice($this->ranges, $index, 1);
+   124   447x          } elseif ($joinsAbove) {
+   125     8x              $this->ranges[$index - 1] = [$packetNumber, $this->ranges[$index - 1][1]];
+   126   447x          } elseif ($joinsBelow) {
+   127   383x              $this->ranges[$index] = [$this->ranges[$index][0], $packetNumber];
    128                 } else {
+   129   447x              array_splice($this->ranges, $index, 0, [[$packetNumber, $packetNumber]]);
    130                 }
    131
+   132   447x          while (\count($this->ranges) > self::MAX_RANGES) {
+   133     4x              $dropped = array_pop($this->ranges);
+   134     4x              $this->floor = max($this->floor, $dropped[1]);
    135                 }
    136             }
    137         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
