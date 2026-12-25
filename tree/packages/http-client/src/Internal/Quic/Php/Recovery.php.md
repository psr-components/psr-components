[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Recovery.php`

# `packages/http-client/src/Internal/Quic/Php/Recovery.php`

**100.0%** of lines covered: 151 of 151.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2eb68e9b9c43112d92e7980a9a4b101f58d00f8c/packages/http-client/src/Internal/Quic/Php/Recovery.php) at `2eb68e9`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-25 | no change | 100.0% | [#83 fix\(http-client\): stop tracking ACK-only packets a QUIC server never acknowledges](https://github.com/psr-components/psr-components/pull/83) |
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
     12         final class Recovery
     13         {
     14             public const int PACKET_THRESHOLD = 3;
     15
     16             public const int GRANULARITY = 1_000_000;
     17
     18             public const int PERSISTENT_CONGESTION_THRESHOLD = 3;
     19
     20             public const int MAX_BACKOFF_EXPONENT = 16;
     21
     22             public const int MAX_RTT = 3_600_000_000_000;
     23
     24             public const int MAX_UNACKED_ACK_ONLY = 64;
     25
     26             private const int PROBES = 2;
     27
     28             private int $ackDelayExponent = 3;
     29
     30             /** @var array<string, array<int, SentPacket>> */
     31             private array $sent = ['Initial' => [], 'Handshake' => [], 'Application' => []];
     32
     33             /** @var array<string, array<int, true>> */
     34             private array $ackOnly = ['Initial' => [], 'Handshake' => [], 'Application' => []];
     35
     36             /** @var array<string, int> */
     37             private array $largestSent = [];
     38
     39             /** @var array<string, int> */
     40             private array $largestAcked = [];
     41
     42             /** @var array<string, int> */
     43             private array $lossTime = [];
     44
     45             /** @var array<string, int> */
     46             private array $lastAckEliciting = [];
     47
     48             /** @var array<string, int> */
     49             private array $ackElicitingInFlight = ['Initial' => 0, 'Handshake' => 0, 'Application' => 0];
     50
     51             private int $ptoCount = 0;
     52
     53             private ?int $armedAt = null;
     54
     55             private ?int $firstSampleAt = null;
     56
     57             private bool $handshakeAcked = false;
     58
+    59   641x      public function __construct(private readonly Rtt $rtt, private readonly NewReno $cc, private int $maxAckDelayNs) {}
     60
+    61   517x      public function peerParameters(int $ackDelayExponent, int $maxAckDelayNs): void
     62             {
+    63   517x          $this->ackDelayExponent = $ackDelayExponent;
+    64   517x          $this->maxAckDelayNs = $maxAckDelayNs;
     65             }
     66
+    67   641x      public function sent(SentPacket $packet): void
     68             {
+    69   641x          $space = $packet->space->name;
+    70   641x          $this->sent[$space][$packet->number] = $packet;
+    71   641x          $this->largestSent[$space] = $packet->number;
     72
+    73   641x          if (!$packet->inFlight) {
+    74   545x              if (!$packet->ackEliciting) {
+    75   545x                  $this->ackOnly[$space][$packet->number] = true;
     76
+    77   545x                  if (\count($this->ackOnly[$space]) > self::MAX_UNACKED_ACK_ONLY) {
+    78     5x                      $oldest = array_key_first($this->ackOnly[$space]);
+    79     5x                      unset($this->ackOnly[$space][$oldest], $this->sent[$space][$oldest]);
     80                         }
     81                     }
     82
+    83   545x              return;
     84                 }
     85
+    86   639x          if ($packet->ackEliciting) {
+    87   637x              $this->lastAckEliciting[$space] = $packet->timeSent;
+    88   637x              ++$this->ackElicitingInFlight[$space];
     89                 }
     90
+    91   639x          $this->cc->sent($packet);
+    92   639x          $this->armedAt = $packet->timeSent;
     93             }
     94
     95             /**
     96              * @return array{list<SentPacket>, list<SentPacket>}
     97              */
+    98   587x      public function acked(Space $space, Ack $ack, int $now, bool $handshakeConfirmed): array
     99             {
+   100   587x          $name = $space->name;
    101
+   102   587x          if (!isset($this->largestSent[$name]) || $ack->largest > $this->largestSent[$name]) {
+   103     3x              throw new ProtocolError(TransportError::ProtocolViolation, \sprintf('The peer acknowledged packet %d in the %s space, which we never sent; close the connection with PROTOCOL_VIOLATION.', $ack->largest, $name), null === $ack->ecn ? 0x02 : 0x03);
    104                 }
    105
+   106   584x          $this->largestAcked[$name] = max($this->largestAcked[$name] ?? $ack->largest, $ack->largest);
    107
+   108   584x          if (Space::Handshake === $space) {
+   109   457x              $this->handshakeAcked = true;
    110                 }
    111
+   112   584x          $acked = $this->removeAcked($name, $ack->ranges);
+   113   584x          if ([] === $acked) {
+   114     5x              return [[], []];
    115                 }
    116
+   117   584x          $newest = $acked[\count($acked) - 1];
+   118   584x          if ($newest->number === $ack->largest && array_any($acked, static fn(SentPacket $packet): bool => $packet->ackEliciting)) {
+   119   580x              $this->rtt->sample(min($now - $newest->timeSent, self::MAX_RTT), $this->ackDelay($space, $ack->delay), $handshakeConfirmed, $this->maxAckDelayNs);
+   120   580x              $this->firstSampleAt ??= $now;
    121                 }
    122
+   123   584x          $lost = $this->detectLost($name, $now);
+   124   584x          $this->lose($lost, $now);
+   125   584x          $this->cc->acked($acked);
    126
+   127   584x          if ($this->handshakeAcked || $handshakeConfirmed) {
+   128   483x              $this->ptoCount = 0;
    129                 }
    130
+   131   584x          $this->armedAt = $now;
    132
+   133   584x          return [$acked, $lost];
    134             }
    135
+   136   594x      public function timer(bool $handshakeConfirmed): ?int
    137             {
+   138   594x          [$lossTime] = $this->earliestLoss();
+   139   594x          if (null !== $lossTime) {
+   140    10x              return $lossTime;
    141                 }
    142
+   143   590x          if (0 === array_sum($this->ackElicitingInFlight) && ($this->handshakeAcked || $handshakeConfirmed)) {
+   144   441x              return null;
    145                 }
    146
+   147   588x          return $this->probe($handshakeConfirmed)[0];
    148             }
    149
    150             /**
    151              * @return array{list<SentPacket>, int, ?Space}
    152              */
+   153   535x      public function timeout(int $now, bool $handshakeConfirmed, bool $hasHandshakeKeys): array
    154             {
+   155   535x          [$lossTime, $lossSpace] = $this->earliestLoss();
+   156   535x          if (null !== $lossTime) {
+   157     7x              if ($lossTime > $now) {
+   158     6x                  return [[], 0, null];
    159                     }
    160
+   161     5x              $lost = $this->detectLost($lossSpace, $now);
+   162     5x              $this->lose($lost, $now);
+   163     5x              $this->armedAt = $now;
    164
+   165     5x              return [$lost, 0, null];
    166                 }
    167
+   168   534x          $at = $this->timer($handshakeConfirmed);
+   169   534x          if (null === $at || $at > $now) {
+   170   509x              return [[], 0, null];
    171                 }
    172
+   173    91x          [, $space] = $this->probe($handshakeConfirmed);
+   174    91x          ++$this->ptoCount;
+   175    91x          $this->armedAt = $now;
    176
+   177    91x          if (null === $space) {
+   178    10x              return [[], 1, $hasHandshakeKeys ? Space::Handshake : Space::Initial];
    179                 }
    180
+   181    88x          return [[], self::PROBES, $space];
    182             }
    183
+   184   519x      public function discard(Space $space): void
    185             {
+   186   519x          $name = $space->name;
+   187   519x          $this->cc->discard(array_values($this->sent[$name]));
+   188   519x          $this->sent[$name] = [];
+   189   519x          $this->ackOnly[$name] = [];
+   190   519x          $this->ackElicitingInFlight[$name] = 0;
+   191   519x          unset($this->lossTime[$name], $this->lastAckEliciting[$name]);
+   192   519x          $this->ptoCount = 0;
    193             }
    194
+   195    79x      public function oldest(Space $space): ?SentPacket
    196             {
+   197    79x          return array_find($this->sent[$space->name], static fn(SentPacket $packet): bool => $packet->ackEliciting && $packet->inFlight);
    198             }
    199
+   200     5x      public function tracked(): int
    201             {
+   202     5x          return array_sum(array_map(\count(...), $this->sent));
    203             }
    204
+   205   589x      public function pto(): int
    206             {
+   207   589x          return $this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY) + $this->maxAckDelayNs;
    208             }
    209
+   210     9x      public function ptoCount(): int
    211             {
+   212     9x          return $this->ptoCount;
    213             }
    214
    215             /**
    216              * @param list<array{int, int}> $ranges
    217              * @return list<SentPacket>
    218              */
+   219   584x      private function removeAcked(string $space, array $ranges): array
    220             {
+   221   584x          $ascending = array_reverse($ranges);
+   222   584x          $count = \count($ascending);
+   223   584x          $index = 0;
+   224   584x          $acked = [];
    225
+   226   584x          foreach ($this->sent[$space] as $number => $packet) {
+   227   584x              while ($index < $count && $ascending[$index][1] < $number) {
+   228   350x                  ++$index;
    229                     }
    230
+   231   584x              if ($index === $count) {
+   232   346x                  break;
    233                     }
    234
+   235   584x              if ($number >= $ascending[$index][0]) {
+   236   584x                  $acked[] = $this->remove($packet);
    237                     }
    238                 }
    239
+   240   584x          return $acked;
    241             }
    242
    243             /**
    244              * @return list<SentPacket>
    245              */
+   246   584x      private function detectLost(string $space, int $now): array
    247             {
+   248   584x          unset($this->lossTime[$space]);
+   249   584x          $largest = $this->largestAcked[$space] ?? -1;
+   250   584x          $delay = max(intdiv(9 * max($this->rtt->latest(), $this->rtt->smoothed()), 8), self::GRANULARITY);
+   251   584x          $lostBefore = $now - $delay;
+   252   584x          $lost = [];
    253
+   254   584x          foreach ($this->sent[$space] as $number => $packet) {
+   255   364x              if ($number > $largest) {
+   256   346x                  break;
    257                     }
    258
+   259    50x              if ($packet->timeSent <= $lostBefore || $largest >= $number + self::PACKET_THRESHOLD) {
+   260    44x                  $lost[] = $this->remove($packet);
    261
+   262    44x                  continue;
    263                     }
    264
+   265    16x              $this->lossTime[$space] = min($this->lossTime[$space] ?? PHP_INT_MAX, $packet->timeSent + $delay);
    266                 }
    267
+   268   584x          return $lost;
    269             }
    270
+   271   584x      private function remove(SentPacket $packet): SentPacket
    272             {
+   273   584x          $space = $packet->space->name;
+   274   584x          unset($this->sent[$space][$packet->number], $this->ackOnly[$space][$packet->number]);
    275
+   276   584x          if ($packet->ackEliciting && $packet->inFlight) {
+   277   581x              --$this->ackElicitingInFlight[$space];
    278                 }
    279
+   280   584x          return $packet;
    281             }
    282
    283             /**
    284              * @param list<SentPacket> $lost
    285              */
+   286   584x      private function lose(array $lost, int $now): void
    287             {
+   288   584x          if ([] !== $lost) {
+   289    44x              $this->cc->lost($lost, $now, $this->persistent($lost));
    290                 }
    291             }
    292
    293             /**
    294              * @param list<SentPacket> $lost
    295              */
+   296    44x      private function persistent(array $lost): bool
    297             {
+   298    44x          if (null === $this->firstSampleAt) {
+   299     1x              return false;
    300                 }
    301
+   302    43x          $duration = ($this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY) + $this->maxAckDelayNs) * self::PERSISTENT_CONGESTION_THRESHOLD;
+   303    43x          $start = null;
+   304    43x          $previous = null;
    305
+   306    43x          foreach ($lost as $packet) {
+   307    43x              if ($packet->timeSent <= $this->firstSampleAt) {
+   308    19x                  continue;
    309                     }
    310
+   311    27x              if (null !== $previous && $packet->number !== $previous + 1) {
+   312     4x                  $start = null;
    313                     }
    314
+   315    27x              $previous = $packet->number;
    316
+   317    27x              if (!$packet->ackEliciting) {
+   318     5x                  continue;
    319                     }
    320
+   321    27x              $start ??= $packet->timeSent;
    322
+   323    27x              if ($packet->timeSent - $start > $duration) {
+   324     1x                  return true;
    325                     }
    326                 }
    327
+   328    42x          return false;
    329             }
    330
    331             /**
    332              * @return array{?int, string}
    333              */
+   334   594x      private function earliestLoss(): array
    335             {
+   336   594x          $time = null;
+   337   594x          $space = Space::Initial->name;
    338
+   339   594x          foreach ($this->lossTime as $candidate => $at) {
+   340    11x              if (null === $time || $at < $time) {
+   341    11x                  $time = $at;
+   342    11x                  $space = $candidate;
    343                     }
    344                 }
    345
+   346   594x          return [$time, $space];
    347             }
    348
    349             /**
    350              * @return array{?int, ?Space}
    351              */
+   352   588x      private function probe(bool $handshakeConfirmed): array
    353             {
+   354   588x          $backoff = 1 << min($this->ptoCount, self::MAX_BACKOFF_EXPONENT);
+   355   588x          $duration = ($this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY)) * $backoff;
    356
+   357   588x          if (0 === array_sum($this->ackElicitingInFlight)) {
+   358   505x              return [null === $this->armedAt ? null : $this->armedAt + $duration, null];
    359                 }
    360
+   361   588x          $time = null;
+   362   588x          $space = null;
    363
+   364   588x          foreach (Space::cases() as $candidate) {
+   365   588x              if (0 === $this->ackElicitingInFlight[$candidate->name]) {
+   366   587x                  continue;
    367                     }
    368
+   369   588x              if (Space::Application === $candidate) {
+   370   397x                  if (!$handshakeConfirmed) {
+   371   320x                      break;
    372                         }
    373
+   374   224x                  $duration += $this->maxAckDelayNs * $backoff;
    375                     }
    376
+   377   588x              $at = ($this->lastAckEliciting[$candidate->name] ?? 0) + $duration;
+   378   588x              if (null === $time || $at < $time) {
+   379   588x                  $time = $at;
+   380   588x                  $space = $candidate;
    381                     }
    382                 }
    383
+   384   588x          return [$time, $space];
    385             }
    386
+   387   580x      private function ackDelay(Space $space, int $delay): int
    388             {
+   389   580x          if (Space::Initial === $space) {
+   390   551x              return 0;
    391                 }
    392
+   393   482x          if ($delay > intdiv(PHP_INT_MAX, 1_000) >> $this->ackDelayExponent) {
+   394     2x              return PHP_INT_MAX;
    395                 }
    396
+   397   482x          return ($delay << $this->ackDelayExponent) * 1_000;
    398             }
    399         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
