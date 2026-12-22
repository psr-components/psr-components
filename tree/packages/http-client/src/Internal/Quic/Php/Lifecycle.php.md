[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Lifecycle.php`

# `packages/http-client/src/Internal/Quic/Php/Lifecycle.php`

**100.0%** of lines covered: 41 of 41.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/Quic/Php/Lifecycle.php) at `9babd60`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#56 feat\(http-client\): HTTP/3 with Http3::Only](https://github.com/psr-components/psr-components/pull/56) |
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
      7         use PsrComponents\Http\Client\Internal\Io\Failure;
      8         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
      9
     10         /**
     11          * @internal
     12          */
     13         final class Lifecycle
     14         {
     15             private const int MAX_IDLE_TIMEOUT_MS = 86_400_000;
     16
     17             private const int CLOSE_INTERVAL_NS = 10_000_000;
     18
     19             private const int NS_PER_MS = 1_000_000;
     20
     21             private const int PTO_PERIODS = 3;
     22
     23             private ?Failure $failure = null;
     24
     25             /** @var array{PacketSpace, ConnectionClose}|null */
     26             private ?array $close = null;
     27
     28             private bool $closeDue = false;
     29
     30             private ?int $lastClose = null;
     31
     32             private ?int $closingUntil = null;
     33
     34             private int $idleTimeoutMs;
     35
     36             private ?int $idleSince = null;
     37
     38             private bool $replied = false;
     39
     40             private bool $sentSinceReceived = false;
     41
     42             private bool $keepAlive = false;
     43
     44             private ?int $pinged = null;
     45
+    46   447x      public function __construct(private readonly Recovery $recovery, int $idleTimeoutMs)
     47             {
+    48   447x          $this->idleTimeoutMs = min($idleTimeoutMs, self::MAX_IDLE_TIMEOUT_MS);
     49             }
     50
+    51   394x      public function negotiate(int $peerIdleTimeoutMs): void
     52             {
+    53   394x          $peer = min($peerIdleTimeoutMs, self::MAX_IDLE_TIMEOUT_MS);
+    54   394x          $this->idleTimeoutMs = $this->idleTimeoutMs === 0 ? $peer : ($peer === 0 ? $this->idleTimeoutMs : min($this->idleTimeoutMs, $peer));
     55             }
     56
+    57   226x      public function keepAlive(bool $on): void
     58             {
+    59   226x          $this->keepAlive = $on;
     60             }
     61
+    62   396x      public function pingDue(int $now): bool
     63             {
+    64   396x          $ping = $this->ping();
     65
+    66   396x          if ($ping === null || $now < $ping) {
+    67   396x              return false;
     68                 }
     69
+    70     1x          $this->pinged = $now;
     71
+    72     1x          return true;
     73             }
     74
+    75   446x      public function failure(): ?Failure
     76             {
+    77   446x          return $this->failure;
     78             }
     79
+    80    47x      public function fail(Failure $failure): void
     81             {
+    82    47x          $this->failure = $failure;
     83             }
     84
+    85    89x      public function close(Failure $failure, PacketSpace $space, ConnectionClose $frame): void
     86             {
+    87    89x          $this->failure = $failure;
+    88    89x          $this->close = [$space, $frame];
+    89    89x          $this->closeDue = true;
     90             }
     91
+    92   418x      public function received(int $now): void
     93             {
+    94   418x          $this->idleSince = $now;
+    95   418x          $this->replied = true;
+    96   418x          $this->sentSinceReceived = false;
     97             }
     98
+    99   446x      public function sent(int $now): void
    100             {
+   101   446x          if (!$this->sentSinceReceived) {
+   102   446x              $this->idleSince = $now;
+   103   446x              $this->sentSinceReceived = true;
    104                 }
    105             }
    106
+   107   447x      public function ended(int $now): bool
    108             {
+   109   447x          $deadline = $this->deadline();
    110
+   111   447x          if (!$this->failure instanceof Failure && $deadline !== null && $now >= $deadline) {
+   112    13x              $this->failure = Failures::idle($this->idle(), $this->replied);
    113                 }
    114
+   115   447x          if ($this->closingUntil !== null && $now >= $this->closingUntil) {
+   116     1x              $this->close = null;
    117                 }
    118
+   119   447x          return $this->failure instanceof Failure;
    120             }
    121
+   122   432x      public function timer(): ?int
    123             {
+   124   432x          if ($this->failure instanceof Failure) {
+   125    81x              return $this->close === null ? null : $this->closingUntil;
    126                 }
    127
+   128   431x          $times = array_filter([$this->deadline(), $this->ping()], static fn(?int $time): bool => $time !== null);
    129
+   130   431x          return $times === [] ? null : min($times);
    131             }
    132
+   133    15x      public function answer(int $now): void
    134             {
+   135    15x          $this->closeDue = $this->closeDue || ($this->close !== null && $now - ($this->lastClose ?? $now) >= self::CLOSE_INTERVAL_NS);
    136             }
    137
    138             /**
    139              * @return array{PacketSpace, ConnectionClose}|null
    140              */
+   141   148x      public function closing(int $now): ?array
    142             {
+   143   148x          if (!$this->closeDue || $this->close === null) {
+   144   147x              return null;
    145                 }
    146
+   147    89x          $this->closeDue = false;
+   148    89x          $this->lastClose = $now;
+   149    89x          $this->closingUntil ??= $now + self::PTO_PERIODS * $this->recovery->pto();
    150
+   151    89x          return $this->close;
    152             }
    153
+   154   418x      public function keepPreviousKeysUntil(int $now): int
    155             {
+   156   418x          return $now + self::PTO_PERIODS * $this->recovery->pto();
    157             }
    158
+   159   447x      private function deadline(): ?int
    160             {
+   161   447x          return $this->idleSince === null || $this->idleTimeoutMs === 0 ? null : $this->idleSince + $this->idle();
    162             }
    163
+   164   431x      private function ping(): ?int
    165             {
+   166   431x          return !$this->keepAlive || $this->failure instanceof Failure || $this->idleSince === null || $this->idleTimeoutMs === 0 ? null : max($this->idleSince, $this->pinged ?? 0) + intdiv($this->idle(), 2);
    167             }
    168
+   169   444x      private function idle(): int
    170             {
+   171   444x          return max($this->idleTimeoutMs * self::NS_PER_MS, self::PTO_PERIODS * $this->recovery->pto());
    172             }
    173         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
