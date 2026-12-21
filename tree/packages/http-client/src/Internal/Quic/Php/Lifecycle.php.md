[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Lifecycle.php`

# `packages/http-client/src/Internal/Quic/Php/Lifecycle.php`

**100.0%** of lines covered: 33 of 33.

[View on GitHub](https://github.com/psr-components/psr-components/blob/999cced9e4574403523e93006c90cf758bb79ce6/packages/http-client/src/Internal/Quic/Php/Lifecycle.php) at `999cced`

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
+    42   155x      public function __construct(private readonly Recovery $recovery, int $idleTimeoutMs)
     43             {
+    44   155x          $this->idleTimeoutMs = min($idleTimeoutMs, self::MAX_IDLE_TIMEOUT_MS);
     45             }
     46
+    47   135x      public function negotiate(int $peerIdleTimeoutMs): void
     48             {
+    49   135x          $peer = min($peerIdleTimeoutMs, self::MAX_IDLE_TIMEOUT_MS);
+    50   135x          $this->idleTimeoutMs = $this->idleTimeoutMs === 0 ? $peer : ($peer === 0 ? $this->idleTimeoutMs : min($this->idleTimeoutMs, $peer));
     51             }
     52
+    53   155x      public function failure(): ?Failure
     54             {
+    55   155x          return $this->failure;
     56             }
     57
+    58    13x      public function fail(Failure $failure): void
     59             {
+    60    13x          $this->failure = $failure;
     61             }
     62
+    63    25x      public function close(Failure $failure, PacketSpace $space, ConnectionClose $frame): void
     64             {
+    65    25x          $this->failure = $failure;
+    66    25x          $this->close = [$space, $frame];
+    67    25x          $this->closeDue = true;
     68             }
     69
+    70   148x      public function received(int $now): void
     71             {
+    72   148x          $this->idleSince = $now;
+    73   148x          $this->replied = true;
+    74   148x          $this->sentSinceReceived = false;
     75             }
     76
+    77   154x      public function sent(int $now): void
     78             {
+    79   154x          if (!$this->sentSinceReceived) {
+    80   154x              $this->idleSince = $now;
+    81   154x              $this->sentSinceReceived = true;
     82                 }
     83             }
     84
+    85   155x      public function ended(int $now): bool
     86             {
+    87   155x          $deadline = $this->deadline();
     88
+    89   155x          if (!$this->failure instanceof Failure && $deadline !== null && $now >= $deadline) {
+    90    11x              $this->failure = Failures::idle($this->idle(), $this->replied);
     91                 }
     92
+    93   155x          if ($this->closingUntil !== null && $now >= $this->closingUntil) {
+    94     1x              $this->close = null;
     95                 }
     96
+    97   155x          return $this->failure instanceof Failure;
     98             }
     99
+   100   153x      public function timer(): ?int
    101             {
+   102   153x          if ($this->failure instanceof Failure) {
+   103    40x              return $this->close === null ? null : $this->closingUntil;
    104                 }
    105
+   106   152x          return $this->deadline();
    107             }
    108
+   109    12x      public function answer(int $now): void
    110             {
+   111    12x          $this->closeDue = $this->closeDue || ($this->close !== null && $now - ($this->lastClose ?? $now) >= self::CLOSE_INTERVAL_NS);
    112             }
    113
    114             /**
    115              * @return array{PacketSpace, ConnectionClose}|null
    116              */
+   117    49x      public function closing(int $now): ?array
    118             {
+   119    49x          if (!$this->closeDue || $this->close === null) {
+   120    48x              return null;
    121                 }
    122
+   123    25x          $this->closeDue = false;
+   124    25x          $this->lastClose = $now;
+   125    25x          $this->closingUntil ??= $now + self::PTO_PERIODS * $this->recovery->pto();
    126
+   127    25x          return $this->close;
    128             }
    129
+   130   148x      public function keepPreviousKeysUntil(int $now): int
    131             {
+   132   148x          return $now + self::PTO_PERIODS * $this->recovery->pto();
    133             }
    134
+   135   155x      private function deadline(): ?int
    136             {
+   137   155x          return $this->idleSince === null || $this->idleTimeoutMs === 0 ? null : $this->idleSince + $this->idle();
    138             }
    139
+   140   153x      private function idle(): int
    141             {
+   142   153x          return max($this->idleTimeoutMs * self::NS_PER_MS, self::PTO_PERIODS * $this->recovery->pto());
    143             }
    144         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
