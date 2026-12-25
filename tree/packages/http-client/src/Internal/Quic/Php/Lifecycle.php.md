[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Lifecycle.php`

# `packages/http-client/src/Internal/Quic/Php/Lifecycle.php`

**100.0%** of lines covered: 41 of 41.

[View on GitHub](https://github.com/psr-components/psr-components/blob/498f2cc857d4006fc2d07214ac7395068980c879/packages/http-client/src/Internal/Quic/Php/Lifecycle.php) at `498f2cc`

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
      8         use PsrComponents\Http\Client\Internal\Quic\Failures;
      9         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
     10
     11         /**
     12          * @internal
     13          */
     14         final class Lifecycle
     15         {
     16             private const int MAX_IDLE_TIMEOUT_MS = 86_400_000;
     17
     18             private const int CLOSE_INTERVAL_NS = 10_000_000;
     19
     20             private const int NS_PER_MS = 1_000_000;
     21
     22             private const int PTO_PERIODS = 3;
     23
     24             private ?Failure $failure = null;
     25
     26             /** @var array{PacketSpace, ConnectionClose}|null */
     27             private ?array $close = null;
     28
     29             private bool $closeDue = false;
     30
     31             private ?int $lastClose = null;
     32
     33             private ?int $closingUntil = null;
     34
     35             private int $idleTimeoutMs;
     36
     37             private ?int $idleSince = null;
     38
     39             private bool $replied = false;
     40
     41             private bool $sentSinceReceived = false;
     42
     43             private bool $keepAlive = false;
     44
     45             private ?int $pinged = null;
     46
+    47   579x      public function __construct(private readonly Recovery $recovery, int $idleTimeoutMs)
     48             {
+    49   579x          $this->idleTimeoutMs = min($idleTimeoutMs, self::MAX_IDLE_TIMEOUT_MS);
     50             }
     51
+    52   506x      public function negotiate(int $peerIdleTimeoutMs): void
     53             {
+    54   506x          $peer = min($peerIdleTimeoutMs, self::MAX_IDLE_TIMEOUT_MS);
+    55   506x          $this->idleTimeoutMs = $this->idleTimeoutMs === 0 ? $peer : ($peer === 0 ? $this->idleTimeoutMs : min($this->idleTimeoutMs, $peer));
     56             }
     57
+    58   272x      public function keepAlive(bool $on): void
     59             {
+    60   272x          $this->keepAlive = $on;
     61             }
     62
+    63   511x      public function pingDue(int $now): bool
     64             {
+    65   511x          $ping = $this->ping();
     66
+    67   511x          if ($ping === null || $now < $ping) {
+    68   511x              return false;
     69                 }
     70
+    71     2x          $this->pinged = $now;
     72
+    73     2x          return true;
     74             }
     75
+    76   578x      public function failure(): ?Failure
     77             {
+    78   578x          return $this->failure;
     79             }
     80
+    81    60x      public function fail(Failure $failure): void
     82             {
+    83    60x          $this->failure = $failure;
     84             }
     85
+    86   135x      public function close(Failure $failure, PacketSpace $space, ConnectionClose $frame): void
     87             {
+    88   135x          $this->failure = $failure;
+    89   135x          $this->close = [$space, $frame];
+    90   135x          $this->closeDue = true;
     91             }
     92
+    93   538x      public function received(int $now): void
     94             {
+    95   538x          $this->idleSince = $now;
+    96   538x          $this->replied = true;
+    97   538x          $this->sentSinceReceived = false;
     98             }
     99
+   100   578x      public function sent(int $now): void
    101             {
+   102   578x          if (!$this->sentSinceReceived) {
+   103   578x              $this->idleSince = $now;
+   104   578x              $this->sentSinceReceived = true;
    105                 }
    106             }
    107
+   108   579x      public function ended(int $now): bool
    109             {
+   110   579x          $deadline = $this->deadline();
    111
+   112   579x          if (!$this->failure instanceof Failure && $deadline !== null && $now >= $deadline) {
+   113    12x              $this->failure = Failures::idle($this->idle(), $this->replied);
    114                 }
    115
+   116   579x          if ($this->closingUntil !== null && $now >= $this->closingUntil) {
+   117     1x              $this->close = null;
    118                 }
    119
+   120   579x          return $this->failure instanceof Failure;
    121             }
    122
+   123   556x      public function timer(): ?int
    124             {
+   125   556x          if ($this->failure instanceof Failure) {
+   126    98x              return $this->close === null ? null : $this->closingUntil;
    127                 }
    128
+   129   554x          $times = array_filter([$this->deadline(), $this->ping()], static fn(?int $time): bool => $time !== null);
    130
+   131   554x          return $times === [] ? null : min($times);
    132             }
    133
+   134    16x      public function answer(int $now): void
    135             {
+   136    16x          $this->closeDue = $this->closeDue || ($this->close !== null && $now - ($this->lastClose ?? $now) >= self::CLOSE_INTERVAL_NS);
    137             }
    138
    139             /**
    140              * @return array{PacketSpace, ConnectionClose}|null
    141              */
+   142   206x      public function closing(int $now): ?array
    143             {
+   144   206x          if (!$this->closeDue || $this->close === null) {
+   145   201x              return null;
    146                 }
    147
+   148   135x          $this->closeDue = false;
+   149   135x          $this->lastClose = $now;
+   150   135x          $this->closingUntil ??= $now + self::PTO_PERIODS * $this->recovery->pto();
    151
+   152   135x          return $this->close;
    153             }
    154
+   155   538x      public function keepPreviousKeysUntil(int $now): int
    156             {
+   157   538x          return $now + self::PTO_PERIODS * $this->recovery->pto();
    158             }
    159
+   160   579x      private function deadline(): ?int
    161             {
+   162   579x          return $this->idleSince === null || $this->idleTimeoutMs === 0 ? null : $this->idleSince + $this->idle();
    163             }
    164
+   165   554x      private function ping(): ?int
    166             {
+   167   554x          return !$this->keepAlive || $this->failure instanceof Failure || $this->idleSince === null || $this->idleTimeoutMs === 0 ? null : max($this->idleSince, $this->pinged ?? 0) + intdiv($this->idle(), 2);
    168             }
    169
+   170   576x      private function idle(): int
    171             {
+   172   576x          return max($this->idleTimeoutMs * self::NS_PER_MS, self::PTO_PERIODS * $this->recovery->pto());
    173             }
    174         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
