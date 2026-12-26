[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Recovery.php`

# `packages/http-client/src/Internal/Quic/Php/Recovery.php`

**100.0%** of lines covered: 155 of 155.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2b67f7238d857c50d45619720f824a7cd25b920b/packages/http-client/src/Internal/Quic/Php/Recovery.php) at `2b67f72`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-26 | no change | 100.0% | [#99 fix\(http-client\): help a QUIC server recover a handshake whose packets are lost](https://github.com/psr-components/psr-components/pull/99) |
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
     59             private bool $complete = false;
     60
+    61   675x      public function __construct(private readonly Rtt $rtt, private readonly NewReno $cc, private int $maxAckDelayNs) {}
     62
+    63   537x      public function peerParameters(int $ackDelayExponent, int $maxAckDelayNs): void
     64             {
+    65   537x          $this->ackDelayExponent = $ackDelayExponent;
+    66   537x          $this->maxAckDelayNs = $maxAckDelayNs;
     67             }
     68
+    69   538x      public function handshakeComplete(): void
     70             {
+    71   538x          $this->complete = true;
     72
+    73   538x          if ($this->handshakeAcked) {
+    74     5x              $this->ptoCount = 0;
     75                 }
     76             }
     77
+    78   675x      public function sent(SentPacket $packet): void
     79             {
+    80   675x          $space = $packet->space->name;
+    81   675x          $this->sent[$space][$packet->number] = $packet;
+    82   675x          $this->largestSent[$space] = $packet->number;
     83
+    84   675x          if (!$packet->inFlight) {
+    85   567x              if (!$packet->ackEliciting) {
+    86   567x                  $this->ackOnly[$space][$packet->number] = true;
     87
+    88   567x                  if (\count($this->ackOnly[$space]) > self::MAX_UNACKED_ACK_ONLY) {
+    89     4x                      $oldest = array_key_first($this->ackOnly[$space]);
+    90     4x                      unset($this->ackOnly[$space][$oldest], $this->sent[$space][$oldest]);
     91                         }
     92                     }
     93
+    94   567x              return;
     95                 }
     96
+    97   673x          if ($packet->ackEliciting) {
+    98   671x              $this->lastAckEliciting[$space] = $packet->timeSent;
+    99   671x              ++$this->ackElicitingInFlight[$space];
    100                 }
    101
+   102   673x          $this->cc->sent($packet);
+   103   673x          $this->armedAt = $packet->timeSent;
    104             }
    105
    106             /**
    107              * @return array{list<SentPacket>, list<SentPacket>}
    108              */
+   109   617x      public function acked(Space $space, Ack $ack, int $now, bool $handshakeConfirmed): array
    110             {
+   111   617x          $name = $space->name;
    112
+   113   617x          if (!isset($this->largestSent[$name]) || $ack->largest > $this->largestSent[$name]) {
+   114     3x              throw new ProtocolError(TransportError::ProtocolViolation, \sprintf('The peer acknowledged packet %d in the %s space, which we never sent; close the connection with PROTOCOL_VIOLATION.', $ack->largest, $name), null === $ack->ecn ? 0x02 : 0x03);
    115                 }
    116
+   117   614x          $this->largestAcked[$name] = max($this->largestAcked[$name] ?? $ack->largest, $ack->largest);
    118
+   119   614x          if (Space::Handshake === $space) {
+   120   479x              $this->handshakeAcked = true;
    121                 }
    122
+   123   614x          $acked = $this->removeAcked($name, $ack->ranges);
+   124   614x          if ([] === $acked) {
+   125     5x              return [[], []];
    126                 }
    127
+   128   614x          $newest = $acked[\count($acked) - 1];
+   129   614x          if ($newest->number === $ack->largest && array_any($acked, static fn(SentPacket $packet): bool => $packet->ackEliciting)) {
+   130   610x              $this->rtt->sample(min($now - $newest->timeSent, self::MAX_RTT), $this->ackDelay($space, $ack->delay), $handshakeConfirmed, $this->maxAckDelayNs);
+   131   610x              $this->firstSampleAt ??= $now;
    132                 }
    133
+   134   614x          $lost = $this->detectLost($name, $now);
+   135   614x          $this->lose($lost, $now);
+   136   614x          $this->cc->acked($acked);
    137
+   138   614x          if ($this->settled($handshakeConfirmed)) {
+   139   500x              $this->ptoCount = 0;
    140                 }
    141
+   142   614x          $this->armedAt = $now;
    143
+   144   614x          return [$acked, $lost];
    145             }
    146
+   147   623x      public function timer(bool $handshakeConfirmed): ?int
    148             {
+   149   623x          [$lossTime] = $this->earliestLoss();
+   150   623x          if (null !== $lossTime) {
+   151    10x              return $lossTime;
    152                 }
    153
+   154   619x          if (0 === array_sum($this->ackElicitingInFlight) && $this->settled($handshakeConfirmed)) {
+   155   461x              return null;
    156                 }
    157
+   158   616x          return $this->probe($handshakeConfirmed)[0];
    159             }
    160
    161             /**
    162              * @return array{list<SentPacket>, int, ?Space}
    163              */
+   164   560x      public function timeout(int $now, bool $handshakeConfirmed, bool $hasHandshakeKeys): array
    165             {
+   166   560x          [$lossTime, $lossSpace] = $this->earliestLoss();
+   167   560x          if (null !== $lossTime) {
+   168     7x              if ($lossTime > $now) {
+   169     6x                  return [[], 0, null];
    170                     }
    171
+   172     5x              $lost = $this->detectLost($lossSpace, $now);
+   173     5x              $this->lose($lost, $now);
+   174     5x              $this->armedAt = $now;
    175
+   176     5x              return [$lost, 0, null];
    177                 }
    178
+   179   559x          $at = $this->timer($handshakeConfirmed);
+   180   559x          if (null === $at || $at > $now) {
+   181   528x              return [[], 0, null];
    182                 }
    183
+   184   103x          [, $space] = $this->probe($handshakeConfirmed);
+   185   103x          ++$this->ptoCount;
+   186   103x          $this->armedAt = $now;
    187
+   188   103x          if (null === $space) {
+   189    16x              return [[], 1, $hasHandshakeKeys ? Space::Handshake : Space::Initial];
    190                 }
    191
+   192    98x          return [[], self::PROBES, $space];
    193             }
    194
+   195   540x      public function discard(Space $space): void
    196             {
+   197   540x          $name = $space->name;
+   198   540x          $this->cc->discard(array_values($this->sent[$name]));
+   199   540x          $this->sent[$name] = [];
+   200   540x          $this->ackOnly[$name] = [];
+   201   540x          $this->ackElicitingInFlight[$name] = 0;
+   202   540x          unset($this->lossTime[$name], $this->lastAckEliciting[$name]);
+   203   540x          $this->ptoCount = 0;
    204             }
    205
+   206    89x      public function oldest(Space $space): ?SentPacket
    207             {
+   208    89x          return array_find($this->sent[$space->name], static fn(SentPacket $packet): bool => $packet->ackEliciting && $packet->inFlight);
    209             }
    210
+   211     5x      public function tracked(): int
    212             {
+   213     5x          return array_sum(array_map(\count(...), $this->sent));
    214             }
    215
+   216   617x      public function pto(): int
    217             {
+   218   617x          return $this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY) + $this->maxAckDelayNs;
    219             }
    220
+   221    11x      public function ptoCount(): int
    222             {
+   223    11x          return $this->ptoCount;
    224             }
    225
    226             /**
    227              * @param list<array{int, int}> $ranges
    228              * @return list<SentPacket>
    229              */
+   230   614x      private function removeAcked(string $space, array $ranges): array
    231             {
+   232   614x          $ascending = array_reverse($ranges);
+   233   614x          $count = \count($ascending);
+   234   614x          $index = 0;
+   235   614x          $acked = [];
    236
+   237   614x          foreach ($this->sent[$space] as $number => $packet) {
+   238   614x              while ($index < $count && $ascending[$index][1] < $number) {
+   239   368x                  ++$index;
    240                     }
    241
+   242   614x              if ($index === $count) {
+   243   364x                  break;
    244                     }
    245
+   246   614x              if ($number >= $ascending[$index][0]) {
+   247   614x                  $acked[] = $this->remove($packet);
    248                     }
    249                 }
    250
+   251   614x          return $acked;
    252             }
    253
    254             /**
    255              * @return list<SentPacket>
    256              */
+   257   614x      private function detectLost(string $space, int $now): array
    258             {
+   259   614x          unset($this->lossTime[$space]);
+   260   614x          $largest = $this->largestAcked[$space] ?? -1;
+   261   614x          $delay = max(intdiv(9 * max($this->rtt->latest(), $this->rtt->smoothed()), 8), self::GRANULARITY);
+   262   614x          $lostBefore = $now - $delay;
+   263   614x          $lost = [];
    264
+   265   614x          foreach ($this->sent[$space] as $number => $packet) {
+   266   382x              if ($number > $largest) {
+   267   364x                  break;
    268                     }
    269
+   270    54x              if ($packet->timeSent <= $lostBefore || $largest >= $number + self::PACKET_THRESHOLD) {
+   271    48x                  $lost[] = $this->remove($packet);
    272
+   273    48x                  continue;
    274                     }
    275
+   276    17x              $this->lossTime[$space] = min($this->lossTime[$space] ?? PHP_INT_MAX, $packet->timeSent + $delay);
    277                 }
    278
+   279   614x          return $lost;
    280             }
    281
+   282   614x      private function remove(SentPacket $packet): SentPacket
    283             {
+   284   614x          $space = $packet->space->name;
+   285   614x          unset($this->sent[$space][$packet->number], $this->ackOnly[$space][$packet->number]);
    286
+   287   614x          if ($packet->ackEliciting && $packet->inFlight) {
+   288   611x              --$this->ackElicitingInFlight[$space];
    289                 }
    290
+   291   614x          return $packet;
    292             }
    293
    294             /**
    295              * @param list<SentPacket> $lost
    296              */
+   297   614x      private function lose(array $lost, int $now): void
    298             {
+   299   614x          if ([] !== $lost) {
+   300    48x              $this->cc->lost($lost, $now, $this->persistent($lost));
    301                 }
    302             }
    303
    304             /**
    305              * @param list<SentPacket> $lost
    306              */
+   307    48x      private function persistent(array $lost): bool
    308             {
+   309    48x          if (null === $this->firstSampleAt) {
+   310     1x              return false;
    311                 }
    312
+   313    47x          $duration = ($this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY) + $this->maxAckDelayNs) * self::PERSISTENT_CONGESTION_THRESHOLD;
+   314    47x          $start = null;
+   315    47x          $previous = null;
    316
+   317    47x          foreach ($lost as $packet) {
+   318    47x              if ($packet->timeSent <= $this->firstSampleAt) {
+   319    22x                  continue;
    320                     }
    321
+   322    28x              if (null !== $previous && $packet->number !== $previous + 1) {
+   323     4x                  $start = null;
    324                     }
    325
+   326    28x              $previous = $packet->number;
    327
+   328    28x              if (!$packet->ackEliciting) {
+   329     5x                  continue;
    330                     }
    331
+   332    28x              $start ??= $packet->timeSent;
    333
+   334    28x              if ($packet->timeSent - $start > $duration) {
+   335     1x                  return true;
    336                     }
    337                 }
    338
+   339    46x          return false;
    340             }
    341
    342             /**
    343              * @return array{?int, string}
    344              */
+   345   623x      private function earliestLoss(): array
    346             {
+   347   623x          $time = null;
+   348   623x          $space = Space::Initial->name;
    349
+   350   623x          foreach ($this->lossTime as $candidate => $at) {
+   351    11x              if (null === $time || $at < $time) {
+   352    11x                  $time = $at;
+   353    11x                  $space = $candidate;
    354                     }
    355                 }
    356
+   357   623x          return [$time, $space];
    358             }
    359
    360             /**
    361              * @return array{?int, ?Space}
    362              */
+   363   616x      private function probe(bool $handshakeConfirmed): array
    364             {
+   365   616x          $backoff = 1 << min($this->ptoCount, self::MAX_BACKOFF_EXPONENT);
+   366   616x          $duration = ($this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY)) * $backoff;
    367
+   368   616x          if (0 === array_sum($this->ackElicitingInFlight)) {
+   369   526x              return [null === $this->armedAt ? null : $this->armedAt + $duration, null];
    370                 }
    371
+   372   615x          $time = null;
+   373   615x          $space = null;
    374
+   375   615x          foreach (Space::cases() as $candidate) {
+   376   615x              if (0 === $this->ackElicitingInFlight[$candidate->name]) {
+   377   614x                  continue;
    378                     }
    379
+   380   615x              if (Space::Application === $candidate) {
+   381   413x                  if (!$handshakeConfirmed) {
+   382   327x                      break;
    383                         }
    384
+   385   198x                  $duration += $this->maxAckDelayNs * $backoff;
    386                     }
    387
+   388   615x              $at = ($this->lastAckEliciting[$candidate->name] ?? 0) + $duration;
+   389   615x              if (null === $time || $at < $time) {
+   390   615x                  $time = $at;
+   391   615x                  $space = $candidate;
    392                     }
    393                 }
    394
+   395   615x          return [$time, $space];
    396             }
    397
+   398   614x      private function settled(bool $handshakeConfirmed): bool
    399             {
+   400   614x          return $handshakeConfirmed || ($this->handshakeAcked && $this->complete);
    401             }
    402
+   403   610x      private function ackDelay(Space $space, int $delay): int
    404             {
+   405   610x          if (Space::Initial === $space) {
+   406   579x              return 0;
    407                 }
    408
+   409   504x          if ($delay > intdiv(PHP_INT_MAX, 1_000) >> $this->ackDelayExponent) {
+   410     2x              return PHP_INT_MAX;
    411                 }
    412
+   413   504x          return ($delay << $this->ackDelayExponent) * 1_000;
    414             }
    415         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
