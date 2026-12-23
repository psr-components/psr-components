[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `AckTracker.php`

# `packages/http-client/src/Internal/Quic/Php/AckTracker.php`

**100.0%** of lines covered: 56 of 56.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4a5ccf33526c5fcd42569773039d4b91c673ebe/packages/http-client/src/Internal/Quic/Php/AckTracker.php) at `b4a5ccf`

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
+    31   478x      public function received(int $packetNumber, bool $ackEliciting, int $now): bool
     32             {
+    33   478x          if ($packetNumber <= $this->floor || $this->contains($packetNumber)) {
+    34    12x              return false;
     35                 }
     36
+    37   478x          $largest = $this->ranges === [] ? null : $this->ranges[0][1];
+    38   478x          $outOfOrder = null !== $largest && $packetNumber !== $largest + 1;
     39
+    40   478x          $this->insert($packetNumber);
+    41   478x          $this->unreported = true;
     42
+    43   478x          if (null === $largest || $packetNumber > $largest) {
+    44   478x              $this->largestTime = $now;
     45                 }
     46
+    47   478x          if ($ackEliciting) {
+    48   475x              ++$this->pending;
+    49   475x              $this->firstPendingTime ??= $now;
     50
+    51   475x              if ($outOfOrder || $this->pending >= 2) {
+    52   338x                  $this->immediateAt ??= $now;
     53                     }
     54                 }
     55
+    56   478x          return true;
     57             }
     58
+    59   467x      public function frame(int $now, int $ackDelayExponent): ?Ack
     60             {
+    61   467x          if ([] === $this->ranges) {
+    62     2x              return null;
     63                 }
     64
+    65   466x          $micros = intdiv(max(0, $now - $this->largestTime), 1000);
     66
+    67   466x          return new Ack($this->ranges[0][1], $micros >> $ackDelayExponent, $this->ranges);
     68             }
     69
+    70   490x      public function due(int $maxAckDelayNs): ?int
     71             {
+    72   490x          if (null === $this->firstPendingTime) {
+    73   486x              return null;
     74                 }
     75
+    76   456x          return $this->immediateAt ?? $this->firstPendingTime + $maxAckDelayNs;
     77             }
     78
+    79   483x      public function unreported(): bool
     80             {
+    81   483x          return $this->unreported;
     82             }
     83
+    84   454x      public function sent(): void
     85             {
+    86   454x          $this->unreported = false;
+    87   454x          $this->pending = 0;
+    88   454x          $this->firstPendingTime = null;
+    89   454x          $this->immediateAt = null;
     90             }
     91
+    92   377x      public function acknowledged(int $largestAckedOfOurAck): void
     93             {
+    94   377x          $this->floor = max($this->floor, $largestAckedOfOurAck);
+    95   377x          $kept = [];
+    96   377x          foreach ($this->ranges as [$low, $high]) {
+    97   377x              if ($high <= $this->floor) {
+    98    12x                  break;
     99                     }
+   100   377x              $kept[] = [max($low, $this->floor + 1), $high];
    101                 }
+   102   377x          $this->ranges = $kept;
    103             }
    104
+   105   478x      private function contains(int $packetNumber): bool
    106             {
+   107   478x          foreach ($this->ranges as [$low, $high]) {
+   108   419x              if ($packetNumber > $high) {
+   109   416x                  return false;
    110                     }
+   111    20x              if ($packetNumber >= $low) {
+   112    10x                  return true;
    113                     }
    114                 }
    115
+   116   478x          return false;
    117             }
    118
+   119   478x      private function insert(int $packetNumber): void
    120             {
+   121   478x          $index = 0;
+   122   478x          $count = \count($this->ranges);
+   123   478x          while ($index < $count && $this->ranges[$index][0] > $packetNumber) {
+   124    13x              ++$index;
    125                 }
    126
+   127   478x          $joinsAbove = $index > 0 && $this->ranges[$index - 1][0] === $packetNumber + 1;
+   128   478x          $joinsBelow = $index < $count && $this->ranges[$index][1] === $packetNumber - 1;
    129
+   130   478x          if ($joinsAbove && $joinsBelow) {
+   131     7x              $this->ranges[$index - 1] = [$this->ranges[$index][0], $this->ranges[$index - 1][1]];
+   132     7x              array_splice($this->ranges, $index, 1);
+   133   478x          } elseif ($joinsAbove) {
+   134     8x              $this->ranges[$index - 1] = [$packetNumber, $this->ranges[$index - 1][1]];
+   135   478x          } elseif ($joinsBelow) {
+   136   409x              $this->ranges[$index] = [$this->ranges[$index][0], $packetNumber];
    137                 } else {
+   138   478x              array_splice($this->ranges, $index, 0, [[$packetNumber, $packetNumber]]);
    139                 }
    140
+   141   478x          while (\count($this->ranges) > self::MAX_RANGES) {
+   142     4x              $dropped = array_pop($this->ranges);
+   143     4x              $this->floor = max($this->floor, $dropped[1]);
    144                 }
    145             }
    146         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
