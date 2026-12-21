[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `AckTracker.php`

# `packages/http-client/src/Internal/Quic/Php/AckTracker.php`

**100.0%** of lines covered: 53 of 53.

[View on GitHub](https://github.com/psr-components/psr-components/blob/999cced9e4574403523e93006c90cf758bb79ce6/packages/http-client/src/Internal/Quic/Php/AckTracker.php) at `999cced`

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
+    29   170x      public function received(int $packetNumber, bool $ackEliciting, int $now): bool
     30             {
+    31   170x          if ($packetNumber <= $this->floor || $this->contains($packetNumber)) {
+    32    12x              return false;
     33                 }
     34
+    35   170x          $largest = $this->ranges === [] ? null : $this->ranges[0][1];
+    36   170x          $outOfOrder = null !== $largest && $packetNumber !== $largest + 1;
     37
+    38   170x          $this->insert($packetNumber);
     39
+    40   170x          if (null === $largest || $packetNumber > $largest) {
+    41   170x              $this->largestTime = $now;
     42                 }
     43
+    44   170x          if ($ackEliciting) {
+    45   167x              ++$this->pending;
+    46   167x              $this->firstPendingTime ??= $now;
     47
+    48   167x              if ($outOfOrder || $this->pending >= 2) {
+    49    72x                  $this->immediateAt ??= $now;
     50                     }
     51                 }
     52
+    53   170x          return true;
     54             }
     55
+    56   165x      public function frame(int $now, int $ackDelayExponent): ?Ack
     57             {
+    58   165x          if ([] === $this->ranges) {
+    59     2x              return null;
     60                 }
     61
+    62   164x          $micros = intdiv(max(0, $now - $this->largestTime), 1000);
     63
+    64   164x          return new Ack($this->ranges[0][1], $micros >> $ackDelayExponent, $this->ranges);
     65             }
     66
+    67   162x      public function due(int $maxAckDelayNs): ?int
     68             {
+    69   162x          if (null === $this->firstPendingTime) {
+    70   158x              return null;
     71                 }
     72
+    73   154x          return $this->immediateAt ?? $this->firstPendingTime + $maxAckDelayNs;
     74             }
     75
+    76   152x      public function sent(): void
     77             {
+    78   152x          $this->pending = 0;
+    79   152x          $this->firstPendingTime = null;
+    80   152x          $this->immediateAt = null;
     81             }
     82
+    83   108x      public function acknowledged(int $largestAckedOfOurAck): void
     84             {
+    85   108x          $this->floor = max($this->floor, $largestAckedOfOurAck);
+    86   108x          $kept = [];
+    87   108x          foreach ($this->ranges as [$low, $high]) {
+    88   108x              if ($high <= $this->floor) {
+    89     9x                  break;
     90                     }
+    91   108x              $kept[] = [max($low, $this->floor + 1), $high];
     92                 }
+    93   108x          $this->ranges = $kept;
     94             }
     95
+    96   170x      private function contains(int $packetNumber): bool
     97             {
+    98   170x          foreach ($this->ranges as [$low, $high]) {
+    99   142x              if ($packetNumber > $high) {
+   100   139x                  return false;
    101                     }
+   102    20x              if ($packetNumber >= $low) {
+   103    10x                  return true;
    104                     }
    105                 }
    106
+   107   170x          return false;
    108             }
    109
+   110   170x      private function insert(int $packetNumber): void
    111             {
+   112   170x          $index = 0;
+   113   170x          $count = \count($this->ranges);
+   114   170x          while ($index < $count && $this->ranges[$index][0] > $packetNumber) {
+   115    14x              ++$index;
    116                 }
    117
+   118   170x          $joinsAbove = $index > 0 && $this->ranges[$index - 1][0] === $packetNumber + 1;
+   119   170x          $joinsBelow = $index < $count && $this->ranges[$index][1] === $packetNumber - 1;
    120
+   121   170x          if ($joinsAbove && $joinsBelow) {
+   122     7x              $this->ranges[$index - 1] = [$this->ranges[$index][0], $this->ranges[$index - 1][1]];
+   123     7x              array_splice($this->ranges, $index, 1);
+   124   170x          } elseif ($joinsAbove) {
+   125     9x              $this->ranges[$index - 1] = [$packetNumber, $this->ranges[$index - 1][1]];
+   126   170x          } elseif ($joinsBelow) {
+   127   132x              $this->ranges[$index] = [$this->ranges[$index][0], $packetNumber];
    128                 } else {
+   129   170x              array_splice($this->ranges, $index, 0, [[$packetNumber, $packetNumber]]);
    130                 }
    131
+   132   170x          while (\count($this->ranges) > self::MAX_RANGES) {
+   133     4x              $dropped = array_pop($this->ranges);
+   134     4x              $this->floor = max($this->floor, $dropped[1]);
    135                 }
    136             }
    137         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
