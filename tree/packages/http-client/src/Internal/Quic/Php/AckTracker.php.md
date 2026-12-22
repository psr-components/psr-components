[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `AckTracker.php`

# `packages/http-client/src/Internal/Quic/Php/AckTracker.php`

**100.0%** of lines covered: 53 of 53.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/Quic/Php/AckTracker.php) at `9babd60`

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
+    29   442x      public function received(int $packetNumber, bool $ackEliciting, int $now): bool
     30             {
+    31   442x          if ($packetNumber <= $this->floor || $this->contains($packetNumber)) {
+    32    12x              return false;
     33                 }
     34
+    35   442x          $largest = $this->ranges === [] ? null : $this->ranges[0][1];
+    36   442x          $outOfOrder = null !== $largest && $packetNumber !== $largest + 1;
     37
+    38   442x          $this->insert($packetNumber);
     39
+    40   442x          if (null === $largest || $packetNumber > $largest) {
+    41   442x              $this->largestTime = $now;
     42                 }
     43
+    44   442x          if ($ackEliciting) {
+    45   439x              ++$this->pending;
+    46   439x              $this->firstPendingTime ??= $now;
     47
+    48   439x              if ($outOfOrder || $this->pending >= 2) {
+    49   313x                  $this->immediateAt ??= $now;
     50                     }
     51                 }
     52
+    53   442x          return true;
     54             }
     55
+    56   431x      public function frame(int $now, int $ackDelayExponent): ?Ack
     57             {
+    58   431x          if ([] === $this->ranges) {
+    59     2x              return null;
     60                 }
     61
+    62   430x          $micros = intdiv(max(0, $now - $this->largestTime), 1000);
     63
+    64   430x          return new Ack($this->ranges[0][1], $micros >> $ackDelayExponent, $this->ranges);
     65             }
     66
+    67   454x      public function due(int $maxAckDelayNs): ?int
     68             {
+    69   454x          if (null === $this->firstPendingTime) {
+    70   450x              return null;
     71                 }
     72
+    73   420x          return $this->immediateAt ?? $this->firstPendingTime + $maxAckDelayNs;
     74             }
     75
+    76   418x      public function sent(): void
     77             {
+    78   418x          $this->pending = 0;
+    79   418x          $this->firstPendingTime = null;
+    80   418x          $this->immediateAt = null;
     81             }
     82
+    83   351x      public function acknowledged(int $largestAckedOfOurAck): void
     84             {
+    85   351x          $this->floor = max($this->floor, $largestAckedOfOurAck);
+    86   351x          $kept = [];
+    87   351x          foreach ($this->ranges as [$low, $high]) {
+    88   351x              if ($high <= $this->floor) {
+    89    11x                  break;
     90                     }
+    91   351x              $kept[] = [max($low, $this->floor + 1), $high];
     92                 }
+    93   351x          $this->ranges = $kept;
     94             }
     95
+    96   442x      private function contains(int $packetNumber): bool
     97             {
+    98   442x          foreach ($this->ranges as [$low, $high]) {
+    99   388x              if ($packetNumber > $high) {
+   100   385x                  return false;
    101                     }
+   102    20x              if ($packetNumber >= $low) {
+   103    10x                  return true;
    104                     }
    105                 }
    106
+   107   442x          return false;
    108             }
    109
+   110   442x      private function insert(int $packetNumber): void
    111             {
+   112   442x          $index = 0;
+   113   442x          $count = \count($this->ranges);
+   114   442x          while ($index < $count && $this->ranges[$index][0] > $packetNumber) {
+   115    13x              ++$index;
    116                 }
    117
+   118   442x          $joinsAbove = $index > 0 && $this->ranges[$index - 1][0] === $packetNumber + 1;
+   119   442x          $joinsBelow = $index < $count && $this->ranges[$index][1] === $packetNumber - 1;
    120
+   121   442x          if ($joinsAbove && $joinsBelow) {
+   122     7x              $this->ranges[$index - 1] = [$this->ranges[$index][0], $this->ranges[$index - 1][1]];
+   123     7x              array_splice($this->ranges, $index, 1);
+   124   442x          } elseif ($joinsAbove) {
+   125     8x              $this->ranges[$index - 1] = [$packetNumber, $this->ranges[$index - 1][1]];
+   126   442x          } elseif ($joinsBelow) {
+   127   378x              $this->ranges[$index] = [$this->ranges[$index][0], $packetNumber];
    128                 } else {
+   129   442x              array_splice($this->ranges, $index, 0, [[$packetNumber, $packetNumber]]);
    130                 }
    131
+   132   442x          while (\count($this->ranges) > self::MAX_RANGES) {
+   133     4x              $dropped = array_pop($this->ranges);
+   134     4x              $this->floor = max($this->floor, $dropped[1]);
    135                 }
    136             }
    137         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
