[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `NewReno.php`

# `packages/http-client/src/Internal/Quic/Php/NewReno.php`

**100.0%** of lines covered: 39 of 39.

[View on GitHub](https://github.com/psr-components/psr-components/blob/bffd0d35987cbdc057bfc1f38c8ffa148a41ad88/packages/http-client/src/Internal/Quic/Php/NewReno.php) at `bffd0d3`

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
      7         /**
      8          * @internal
      9          */
     10         final class NewReno
     11         {
     12             public const int MAX_DATAGRAM_SIZE = 1_200;
     13
     14             public const int INITIAL_WINDOW = 12_000;
     15
     16             public const int MINIMUM_WINDOW = 2 * self::MAX_DATAGRAM_SIZE;
     17
     18             private int $window = self::INITIAL_WINDOW;
     19
     20             private int $bytesInFlight = 0;
     21
     22             private int $threshold = PHP_INT_MAX;
     23
     24             private ?int $recoveryStart = null;
     25
     26             private int $avoidanceCredit = 0;
     27
     28             private ?int $fullAt = null;
     29
+    30    14x      public function window(): int
     31             {
+    32    14x          return $this->window;
     33             }
     34
+    35     8x      public function bytesInFlight(): int
     36             {
+    37     8x          return $this->bytesInFlight;
     38             }
     39
+    40   609x      public function canSend(int $bytes): bool
     41             {
+    42   609x          return $this->bytesInFlight + $bytes <= $this->window;
     43             }
     44
+    45   665x      public function sent(SentPacket $packet): void
     46             {
+    47   665x          if (!$packet->inFlight) {
+    48     2x              return;
     49                 }
     50
+    51   664x          $this->bytesInFlight += $packet->size;
     52
+    53   664x          if ($this->bytesInFlight + self::MAX_DATAGRAM_SIZE > $this->window) {
+    54    48x              $this->fullAt = max($this->fullAt ?? $packet->timeSent, $packet->timeSent);
     55                 }
     56             }
     57
     58             /**
     59              * @param list<SentPacket> $packets
     60              */
+    61   609x      public function acked(array $packets): void
     62             {
+    63   609x          foreach ($packets as $packet) {
+    64   609x              if (!$packet->inFlight) {
+    65   122x                  continue;
     66                     }
     67
+    68   604x              $this->bytesInFlight -= $packet->size;
     69
+    70   604x              if (!$this->limited($packet->timeSent) || $this->inRecovery($packet->timeSent)) {
+    71   600x                  continue;
     72                     }
     73
+    74    41x              if ($this->window < $this->threshold) {
+    75    39x                  $this->window += $packet->size;
     76
+    77    39x                  continue;
     78                     }
     79
+    80     5x              $this->avoidanceCredit += $packet->size;
+    81     5x              if ($this->avoidanceCredit >= $this->window) {
+    82     5x                  $this->avoidanceCredit -= $this->window;
+    83     5x                  $this->window += self::MAX_DATAGRAM_SIZE;
     84                     }
     85                 }
     86             }
     87
     88             /**
     89              * @param list<SentPacket> $packets
     90              */
+    91    49x      public function lost(array $packets, int $now, bool $persistent): void
     92             {
+    93    49x          $lastLoss = null;
     94
+    95    49x          foreach ($packets as $packet) {
+    96    49x              if ($packet->inFlight) {
+    97    48x                  $this->bytesInFlight -= $packet->size;
+    98    48x                  $lastLoss = max($lastLoss ?? $packet->timeSent, $packet->timeSent);
     99                     }
    100                 }
    101
+   102    49x          if (null !== $lastLoss && !$this->inRecovery($lastLoss)) {
+   103    48x              $this->recoveryStart = $now;
+   104    48x              $this->threshold = intdiv($this->window, 2);
+   105    48x              $this->window = max($this->threshold, self::MINIMUM_WINDOW);
+   106    48x              $this->avoidanceCredit = 0;
    107                 }
    108
+   109    49x          if ($persistent) {
+   110     2x              $this->window = self::MINIMUM_WINDOW;
+   111     2x              $this->recoveryStart = null;
    112                 }
    113             }
    114
    115             /**
    116              * @param list<SentPacket> $packets
    117              */
+   118   537x      public function discard(array $packets): void
    119             {
+   120   537x          foreach ($packets as $packet) {
+   121   537x              if ($packet->inFlight) {
+   122    32x                  $this->bytesInFlight -= $packet->size;
    123                     }
    124                 }
    125             }
    126
+   127   604x      private function limited(int $timeSent): bool
    128             {
+   129   604x          return null !== $this->fullAt && $timeSent <= $this->fullAt;
    130             }
    131
+   132    83x      private function inRecovery(int $timeSent): bool
    133             {
+   134    83x          return null !== $this->recoveryStart && $timeSent <= $this->recoveryStart;
    135             }
    136         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
