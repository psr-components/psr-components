[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `AckTracker.php`

# `packages/http-client/src/Internal/Quic/Php/AckTracker.php`

**100.0%** of lines covered: 56 of 56.

[View on GitHub](https://github.com/psr-components/psr-components/blob/76e303ad3c690744d43aa118b004a7f7ef60522a/packages/http-client/src/Internal/Quic/Php/AckTracker.php) at `76e303a`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    31   491x      public function received(int $packetNumber, bool $ackEliciting, int $now): bool
     32             {
+    33   491x          if ($packetNumber <= $this->floor || $this->contains($packetNumber)) {
+    34    12x              return false;
     35                 }
     36
+    37   491x          $largest = $this->ranges === [] ? null : $this->ranges[0][1];
+    38   491x          $outOfOrder = null !== $largest && $packetNumber !== $largest + 1;
     39
+    40   491x          $this->insert($packetNumber);
+    41   491x          $this->unreported = true;
     42
+    43   491x          if (null === $largest || $packetNumber > $largest) {
+    44   491x              $this->largestTime = $now;
     45                 }
     46
+    47   491x          if ($ackEliciting) {
+    48   488x              ++$this->pending;
+    49   488x              $this->firstPendingTime ??= $now;
     50
+    51   488x              if ($outOfOrder || $this->pending >= 2) {
+    52   351x                  $this->immediateAt ??= $now;
     53                     }
     54                 }
     55
+    56   491x          return true;
     57             }
     58
+    59   480x      public function frame(int $now, int $ackDelayExponent): ?Ack
     60             {
+    61   480x          if ([] === $this->ranges) {
+    62     2x              return null;
     63                 }
     64
+    65   479x          $micros = intdiv(max(0, $now - $this->largestTime), 1000);
     66
+    67   479x          return new Ack($this->ranges[0][1], $micros >> $ackDelayExponent, $this->ranges);
     68             }
     69
+    70   503x      public function due(int $maxAckDelayNs): ?int
     71             {
+    72   503x          if (null === $this->firstPendingTime) {
+    73   499x              return null;
     74                 }
     75
+    76   469x          return $this->immediateAt ?? $this->firstPendingTime + $maxAckDelayNs;
     77             }
     78
+    79   496x      public function unreported(): bool
     80             {
+    81   496x          return $this->unreported;
     82             }
     83
+    84   467x      public function sent(): void
     85             {
+    86   467x          $this->unreported = false;
+    87   467x          $this->pending = 0;
+    88   467x          $this->firstPendingTime = null;
+    89   467x          $this->immediateAt = null;
     90             }
     91
+    92   390x      public function acknowledged(int $largestAckedOfOurAck): void
     93             {
+    94   390x          $this->floor = max($this->floor, $largestAckedOfOurAck);
+    95   390x          $kept = [];
+    96   390x          foreach ($this->ranges as [$low, $high]) {
+    97   390x              if ($high <= $this->floor) {
+    98    15x                  break;
     99                     }
+   100   390x              $kept[] = [max($low, $this->floor + 1), $high];
    101                 }
+   102   390x          $this->ranges = $kept;
    103             }
    104
+   105   491x      private function contains(int $packetNumber): bool
    106             {
+   107   491x          foreach ($this->ranges as [$low, $high]) {
+   108   432x              if ($packetNumber > $high) {
+   109   429x                  return false;
    110                     }
+   111    20x              if ($packetNumber >= $low) {
+   112    10x                  return true;
    113                     }
    114                 }
    115
+   116   491x          return false;
    117             }
    118
+   119   491x      private function insert(int $packetNumber): void
    120             {
+   121   491x          $index = 0;
+   122   491x          $count = \count($this->ranges);
+   123   491x          while ($index < $count && $this->ranges[$index][0] > $packetNumber) {
+   124    13x              ++$index;
    125                 }
    126
+   127   491x          $joinsAbove = $index > 0 && $this->ranges[$index - 1][0] === $packetNumber + 1;
+   128   491x          $joinsBelow = $index < $count && $this->ranges[$index][1] === $packetNumber - 1;
    129
+   130   491x          if ($joinsAbove && $joinsBelow) {
+   131     7x              $this->ranges[$index - 1] = [$this->ranges[$index][0], $this->ranges[$index - 1][1]];
+   132     7x              array_splice($this->ranges, $index, 1);
+   133   491x          } elseif ($joinsAbove) {
+   134     8x              $this->ranges[$index - 1] = [$packetNumber, $this->ranges[$index - 1][1]];
+   135   491x          } elseif ($joinsBelow) {
+   136   422x              $this->ranges[$index] = [$this->ranges[$index][0], $packetNumber];
    137                 } else {
+   138   491x              array_splice($this->ranges, $index, 0, [[$packetNumber, $packetNumber]]);
    139                 }
    140
+   141   491x          while (\count($this->ranges) > self::MAX_RANGES) {
+   142     4x              $dropped = array_pop($this->ranges);
+   143     4x              $this->floor = max($this->floor, $dropped[1]);
    144                 }
    145             }
    146         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
