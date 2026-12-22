[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Recovery.php`

# `packages/http-client/src/Internal/Quic/Php/Recovery.php`

**100.0%** of lines covered: 144 of 144.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/http-client/src/Internal/Quic/Php/Recovery.php) at `ec97527`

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
     24             private const int PROBES = 2;
     25
     26             private int $ackDelayExponent = 3;
     27
     28             /** @var array<string, array<int, SentPacket>> */
     29             private array $sent = ['Initial' => [], 'Handshake' => [], 'Application' => []];
     30
     31             /** @var array<string, int> */
     32             private array $largestSent = [];
     33
     34             /** @var array<string, int> */
     35             private array $largestAcked = [];
     36
     37             /** @var array<string, int> */
     38             private array $lossTime = [];
     39
     40             /** @var array<string, int> */
     41             private array $lastAckEliciting = [];
     42
     43             /** @var array<string, int> */
     44             private array $ackElicitingInFlight = ['Initial' => 0, 'Handshake' => 0, 'Application' => 0];
     45
     46             private int $ptoCount = 0;
     47
     48             private ?int $armedAt = null;
     49
     50             private ?int $firstSampleAt = null;
     51
     52             private bool $handshakeAcked = false;
     53
+    54   451x      public function __construct(private readonly Rtt $rtt, private readonly NewReno $cc, private int $maxAckDelayNs) {}
     55
+    56   379x      public function peerParameters(int $ackDelayExponent, int $maxAckDelayNs): void
     57             {
+    58   379x          $this->ackDelayExponent = $ackDelayExponent;
+    59   379x          $this->maxAckDelayNs = $maxAckDelayNs;
     60             }
     61
+    62   451x      public function sent(SentPacket $packet): void
     63             {
+    64   451x          $space = $packet->space->name;
+    65   451x          $this->sent[$space][$packet->number] = $packet;
+    66   451x          $this->largestSent[$space] = $packet->number;
     67
+    68   451x          if (!$packet->inFlight) {
+    69   391x              return;
     70                 }
     71
+    72   450x          if ($packet->ackEliciting) {
+    73   449x              $this->lastAckEliciting[$space] = $packet->timeSent;
+    74   449x              ++$this->ackElicitingInFlight[$space];
     75                 }
     76
+    77   450x          $this->cc->sent($packet);
+    78   450x          $this->armedAt = $packet->timeSent;
     79             }
     80
     81             /**
     82              * @return array{list<SentPacket>, list<SentPacket>}
     83              */
+    84   425x      public function acked(Space $space, Ack $ack, int $now, bool $handshakeConfirmed): array
     85             {
+    86   425x          $name = $space->name;
     87
+    88   425x          if (!isset($this->largestSent[$name]) || $ack->largest > $this->largestSent[$name]) {
+    89     3x              throw new ProtocolError(TransportError::ProtocolViolation, \sprintf('The peer acknowledged packet %d in the %s space, which we never sent; close the connection with PROTOCOL_VIOLATION.', $ack->largest, $name), null === $ack->ecn ? 0x02 : 0x03);
     90                 }
     91
+    92   422x          $this->largestAcked[$name] = max($this->largestAcked[$name] ?? $ack->largest, $ack->largest);
     93
+    94   422x          if (Space::Handshake === $space) {
+    95   340x              $this->handshakeAcked = true;
     96                 }
     97
+    98   422x          $acked = $this->removeAcked($name, $ack->ranges);
+    99   422x          if ([] === $acked) {
+   100     4x              return [[], []];
    101                 }
    102
+   103   422x          $newest = $acked[\count($acked) - 1];
+   104   422x          if ($newest->number === $ack->largest && array_any($acked, static fn(SentPacket $packet): bool => $packet->ackEliciting)) {
+   105   420x              $this->rtt->sample(min($now - $newest->timeSent, self::MAX_RTT), $this->ackDelay($space, $ack->delay), $handshakeConfirmed, $this->maxAckDelayNs);
+   106   420x              $this->firstSampleAt ??= $now;
    107                 }
    108
+   109   422x          $lost = $this->detectLost($name, $now);
+   110   422x          $this->lose($lost, $now);
+   111   422x          $this->cc->acked($acked);
    112
+   113   422x          if ($this->handshakeAcked || $handshakeConfirmed) {
+   114   363x              $this->ptoCount = 0;
    115                 }
    116
+   117   422x          $this->armedAt = $now;
    118
+   119   422x          return [$acked, $lost];
    120             }
    121
+   122   423x      public function timer(bool $handshakeConfirmed): ?int
    123             {
+   124   423x          [$lossTime] = $this->earliestLoss();
+   125   423x          if (null !== $lossTime) {
+   126    10x              return $lossTime;
    127                 }
    128
+   129   419x          if (0 === array_sum($this->ackElicitingInFlight) && ($this->handshakeAcked || $handshakeConfirmed)) {
+   130   328x              return null;
    131                 }
    132
+   133   418x          return $this->probe($handshakeConfirmed)[0];
    134             }
    135
    136             /**
    137              * @return array{list<SentPacket>, int, ?Space}
    138              */
+   139   387x      public function timeout(int $now, bool $handshakeConfirmed, bool $hasHandshakeKeys): array
    140             {
+   141   387x          [$lossTime, $lossSpace] = $this->earliestLoss();
+   142   387x          if (null !== $lossTime) {
+   143     7x              if ($lossTime > $now) {
+   144     5x                  return [[], 0, null];
    145                     }
    146
+   147     6x              $lost = $this->detectLost($lossSpace, $now);
+   148     6x              $this->lose($lost, $now);
+   149     6x              $this->armedAt = $now;
    150
+   151     6x              return [$lost, 0, null];
    152                 }
    153
+   154   386x          $at = $this->timer($handshakeConfirmed);
+   155   386x          if (null === $at || $at > $now) {
+   156   374x              return [[], 0, null];
    157                 }
    158
+   159    46x          [, $space] = $this->probe($handshakeConfirmed);
+   160    46x          ++$this->ptoCount;
+   161    46x          $this->armedAt = $now;
    162
+   163    46x          if (null === $space) {
+   164     2x              return [[], 1, $hasHandshakeKeys ? Space::Handshake : Space::Initial];
    165                 }
    166
+   167    44x          return [[], self::PROBES, $space];
    168             }
    169
+   170   375x      public function discard(Space $space): void
    171             {
+   172   375x          $name = $space->name;
+   173   375x          $this->cc->discard(array_values($this->sent[$name]));
+   174   375x          $this->sent[$name] = [];
+   175   375x          $this->ackElicitingInFlight[$name] = 0;
+   176   375x          unset($this->lossTime[$name], $this->lastAckEliciting[$name]);
+   177   375x          $this->ptoCount = 0;
    178             }
    179
+   180     1x      public function tracked(): int
    181             {
+   182     1x          return array_sum(array_map(\count(...), $this->sent));
    183             }
    184
+   185   403x      public function pto(): int
    186             {
+   187   403x          return $this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY) + $this->maxAckDelayNs;
    188             }
    189
+   190     9x      public function ptoCount(): int
    191             {
+   192     9x          return $this->ptoCount;
    193             }
    194
    195             /**
    196              * @param list<array{int, int}> $ranges
    197              * @return list<SentPacket>
    198              */
+   199   422x      private function removeAcked(string $space, array $ranges): array
    200             {
+   201   422x          $ascending = array_reverse($ranges);
+   202   422x          $count = \count($ascending);
+   203   422x          $index = 0;
+   204   422x          $acked = [];
    205
+   206   422x          foreach ($this->sent[$space] as $number => $packet) {
+   207   422x              while ($index < $count && $ascending[$index][1] < $number) {
+   208   257x                  ++$index;
    209                     }
    210
+   211   422x              if ($index === $count) {
+   212   254x                  break;
    213                     }
    214
+   215   422x              if ($number >= $ascending[$index][0]) {
+   216   422x                  $acked[] = $this->remove($packet);
    217                     }
    218                 }
    219
+   220   422x          return $acked;
    221             }
    222
    223             /**
    224              * @return list<SentPacket>
    225              */
+   226   422x      private function detectLost(string $space, int $now): array
    227             {
+   228   422x          unset($this->lossTime[$space]);
+   229   422x          $largest = $this->largestAcked[$space] ?? -1;
+   230   422x          $delay = max(intdiv(9 * max($this->rtt->latest(), $this->rtt->smoothed()), 8), self::GRANULARITY);
+   231   422x          $lostBefore = $now - $delay;
+   232   422x          $lost = [];
    233
+   234   422x          foreach ($this->sent[$space] as $number => $packet) {
+   235   268x              if ($number > $largest) {
+   236   254x                  break;
    237                     }
    238
+   239    39x              if ($packet->timeSent <= $lostBefore || $largest >= $number + self::PACKET_THRESHOLD) {
+   240    34x                  $lost[] = $this->remove($packet);
    241
+   242    34x                  continue;
    243                     }
    244
+   245    13x              $this->lossTime[$space] = min($this->lossTime[$space] ?? PHP_INT_MAX, $packet->timeSent + $delay);
    246                 }
    247
+   248   422x          return $lost;
    249             }
    250
+   251   422x      private function remove(SentPacket $packet): SentPacket
    252             {
+   253   422x          $space = $packet->space->name;
+   254   422x          unset($this->sent[$space][$packet->number]);
    255
+   256   422x          if ($packet->ackEliciting && $packet->inFlight) {
+   257   421x              --$this->ackElicitingInFlight[$space];
    258                 }
    259
+   260   422x          return $packet;
    261             }
    262
    263             /**
    264              * @param list<SentPacket> $lost
    265              */
+   266   422x      private function lose(array $lost, int $now): void
    267             {
+   268   422x          if ([] !== $lost) {
+   269    34x              $this->cc->lost($lost, $now, $this->persistent($lost));
    270                 }
    271             }
    272
    273             /**
    274              * @param list<SentPacket> $lost
    275              */
+   276    34x      private function persistent(array $lost): bool
    277             {
+   278    34x          if (null === $this->firstSampleAt) {
+   279     1x              return false;
    280                 }
    281
+   282    33x          $duration = ($this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY) + $this->maxAckDelayNs) * self::PERSISTENT_CONGESTION_THRESHOLD;
+   283    33x          $start = null;
+   284    33x          $previous = null;
    285
+   286    33x          foreach ($lost as $packet) {
+   287    33x              if ($packet->timeSent <= $this->firstSampleAt) {
+   288    13x                  continue;
    289                     }
    290
+   291    23x              if (null !== $previous && $packet->number !== $previous + 1) {
+   292     3x                  $start = null;
    293                     }
    294
+   295    23x              $previous = $packet->number;
    296
+   297    23x              if (!$packet->ackEliciting) {
+   298     4x                  continue;
    299                     }
    300
+   301    23x              $start ??= $packet->timeSent;
    302
+   303    23x              if ($packet->timeSent - $start > $duration) {
+   304     1x                  return true;
    305                     }
    306                 }
    307
+   308    32x          return false;
    309             }
    310
    311             /**
    312              * @return array{?int, string}
    313              */
+   314   423x      private function earliestLoss(): array
    315             {
+   316   423x          $time = null;
+   317   423x          $space = Space::Initial->name;
    318
+   319   423x          foreach ($this->lossTime as $candidate => $at) {
+   320    11x              if (null === $time || $at < $time) {
+   321    11x                  $time = $at;
+   322    11x                  $space = $candidate;
    323                     }
    324                 }
    325
+   326   423x          return [$time, $space];
    327             }
    328
    329             /**
    330              * @return array{?int, ?Space}
    331              */
+   332   418x      private function probe(bool $handshakeConfirmed): array
    333             {
+   334   418x          $backoff = 1 << min($this->ptoCount, self::MAX_BACKOFF_EXPONENT);
+   335   418x          $duration = ($this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY)) * $backoff;
    336
+   337   418x          if (0 === array_sum($this->ackElicitingInFlight)) {
+   338   367x              return [null === $this->armedAt ? null : $this->armedAt + $duration, null];
    339                 }
    340
+   341   418x          $time = null;
+   342   418x          $space = null;
    343
+   344   418x          foreach (Space::cases() as $candidate) {
+   345   418x              if (0 === $this->ackElicitingInFlight[$candidate->name]) {
+   346   417x                  continue;
    347                     }
    348
+   349   418x              if (Space::Application === $candidate) {
+   350   289x                  if (!$handshakeConfirmed) {
+   351   244x                      break;
    352                         }
    353
+   354   193x                  $duration += $this->maxAckDelayNs * $backoff;
    355                     }
    356
+   357   418x              $at = ($this->lastAckEliciting[$candidate->name] ?? 0) + $duration;
+   358   418x              if (null === $time || $at < $time) {
+   359   418x                  $time = $at;
+   360   418x                  $space = $candidate;
    361                     }
    362                 }
    363
+   364   418x          return [$time, $space];
    365             }
    366
+   367   420x      private function ackDelay(Space $space, int $delay): int
    368             {
+   369   420x          if (Space::Initial === $space) {
+   370   391x              return 0;
    371                 }
    372
+   373   364x          if ($delay > intdiv(PHP_INT_MAX, 1_000) >> $this->ackDelayExponent) {
+   374     2x              return PHP_INT_MAX;
    375                 }
    376
+   377   364x          return ($delay << $this->ackDelayExponent) * 1_000;
    378             }
    379         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
