[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `AckTracker.php`

# `packages/http-client/src/Internal/Quic/Php/AckTracker.php`

**100.0%** of lines covered: 59 of 59.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/http-client/src/Internal/Quic/Php/AckTracker.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-26 | no change | 100.0% | [#99 fix\(http-client\): help a QUIC server recover a handshake whose packets are lost](https://github.com/psr-components/psr-components/pull/99) |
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
     23             private int $largestHeld = 0;
     24
     25             private int $pending = 0;
     26
     27             private ?int $firstPendingTime = null;
     28
     29             private ?int $immediateAt = null;
     30
     31             private bool $unreported = false;
     32
     33             private int $largestEliciting = -1;
     34
+    35   635x      public function received(int $packetNumber, bool $ackEliciting, int $now, int $held = 0): bool
     36             {
+    37   635x          if ($packetNumber <= $this->floor || $this->contains($packetNumber)) {
+    38    17x              return false;
     39                 }
     40
+    41   635x          $largest = $this->ranges === [] ? null : $this->ranges[0][1];
+    42   635x          $outOfOrder = null !== $largest && $packetNumber !== $largest + 1;
     43
+    44   635x          $this->insert($packetNumber);
+    45   635x          $this->unreported = true;
     46
+    47   635x          if (null === $largest || $packetNumber > $largest) {
+    48   635x              $this->largestTime = $now;
+    49   635x              $this->largestHeld = $held;
     50                 }
     51
+    52   635x          if ($ackEliciting) {
+    53   631x              $this->largestEliciting = max($this->largestEliciting, $packetNumber);
+    54   631x              ++$this->pending;
+    55   631x              $this->firstPendingTime ??= $now;
     56
+    57   631x              if ($outOfOrder || $this->pending >= 2) {
+    58   441x                  $this->immediateAt ??= $now;
     59                     }
     60                 }
     61
+    62   635x          return true;
     63             }
     64
+    65   620x      public function frame(int $now, int $ackDelayExponent): ?Ack
     66             {
+    67   620x          if ([] === $this->ranges) {
+    68     2x              return null;
     69                 }
     70
+    71   619x          $micros = intdiv(max(0, $this->largestHeld > 0 ? $this->largestHeld - Recovery::GRANULARITY : $now - $this->largestTime), 1000);
     72
+    73   619x          return new Ack($this->ranges[0][1], $micros >> $ackDelayExponent, $this->ranges);
     74             }
     75
+    76   668x      public function due(int $maxAckDelayNs): ?int
     77             {
+    78   668x          if (null === $this->firstPendingTime) {
+    79   664x              return null;
     80                 }
     81
+    82   604x          return $this->immediateAt ?? $this->firstPendingTime + $maxAckDelayNs;
     83             }
     84
+    85   663x      public function unreported(int $now, int $maxAckDelayNs): bool
     86             {
+    87   663x          return $this->unreported && ($this->largestEliciting <= $this->floor || $now - $this->largestTime <= $maxAckDelayNs);
     88             }
     89
+    90    15x      public function unconfirmed(): bool
     91             {
+    92    15x          return $this->largestEliciting > $this->floor;
     93             }
     94
+    95   604x      public function sent(): void
     96             {
+    97   604x          $this->unreported = false;
+    98   604x          $this->pending = 0;
+    99   604x          $this->firstPendingTime = null;
+   100   604x          $this->immediateAt = null;
    101             }
    102
+   103   495x      public function acknowledged(int $largestAckedOfOurAck): void
    104             {
+   105   495x          $this->floor = max($this->floor, $largestAckedOfOurAck);
+   106   495x          $kept = [];
+   107   495x          foreach ($this->ranges as [$low, $high]) {
+   108   495x              if ($high <= $this->floor) {
+   109    32x                  break;
    110                     }
+   111   492x              $kept[] = [max($low, $this->floor + 1), $high];
    112                 }
+   113   495x          $this->ranges = $kept;
    114             }
    115
+   116   635x      private function contains(int $packetNumber): bool
    117             {
+   118   635x          foreach ($this->ranges as [$low, $high]) {
+   119   549x              if ($packetNumber > $high) {
+   120   546x                  return false;
    121                     }
+   122    25x              if ($packetNumber >= $low) {
+   123    14x                  return true;
    124                     }
    125                 }
    126
+   127   635x          return false;
    128             }
    129
+   130   635x      private function insert(int $packetNumber): void
    131             {
+   132   635x          $index = 0;
+   133   635x          $count = \count($this->ranges);
+   134   635x          while ($index < $count && $this->ranges[$index][0] > $packetNumber) {
+   135    15x              ++$index;
    136                 }
    137
+   138   635x          $joinsAbove = $index > 0 && $this->ranges[$index - 1][0] === $packetNumber + 1;
+   139   635x          $joinsBelow = $index < $count && $this->ranges[$index][1] === $packetNumber - 1;
    140
+   141   635x          if ($joinsAbove && $joinsBelow) {
+   142     9x              $this->ranges[$index - 1] = [$this->ranges[$index][0], $this->ranges[$index - 1][1]];
+   143     9x              array_splice($this->ranges, $index, 1);
+   144   635x          } elseif ($joinsAbove) {
+   145     9x              $this->ranges[$index - 1] = [$packetNumber, $this->ranges[$index - 1][1]];
+   146   635x          } elseif ($joinsBelow) {
+   147   538x              $this->ranges[$index] = [$this->ranges[$index][0], $packetNumber];
    148                 } else {
+   149   635x              array_splice($this->ranges, $index, 0, [[$packetNumber, $packetNumber]]);
    150                 }
    151
+   152   635x          while (\count($this->ranges) > self::MAX_RANGES) {
+   153     5x              $dropped = array_pop($this->ranges);
+   154     5x              $this->floor = max($this->floor, $dropped[1]);
    155                 }
    156             }
    157         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
