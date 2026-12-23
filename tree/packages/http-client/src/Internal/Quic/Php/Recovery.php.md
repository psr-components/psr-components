[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Recovery.php`

# `packages/http-client/src/Internal/Quic/Php/Recovery.php`

**100.0%** of lines covered: 145 of 145.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c382d730027afbdace70f115dc3eaf8d9b6b3a78/packages/http-client/src/Internal/Quic/Php/Recovery.php) at `c382d73`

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
+    54   550x      public function __construct(private readonly Rtt $rtt, private readonly NewReno $cc, private int $maxAckDelayNs) {}
     55
+    56   451x      public function peerParameters(int $ackDelayExponent, int $maxAckDelayNs): void
     57             {
+    58   451x          $this->ackDelayExponent = $ackDelayExponent;
+    59   451x          $this->maxAckDelayNs = $maxAckDelayNs;
     60             }
     61
+    62   550x      public function sent(SentPacket $packet): void
     63             {
+    64   550x          $space = $packet->space->name;
+    65   550x          $this->sent[$space][$packet->number] = $packet;
+    66   550x          $this->largestSent[$space] = $packet->number;
     67
+    68   550x          if (!$packet->inFlight) {
+    69   471x              return;
     70                 }
     71
+    72   549x          if ($packet->ackEliciting) {
+    73   548x              $this->lastAckEliciting[$space] = $packet->timeSent;
+    74   548x              ++$this->ackElicitingInFlight[$space];
     75                 }
     76
+    77   549x          $this->cc->sent($packet);
+    78   549x          $this->armedAt = $packet->timeSent;
     79             }
     80
     81             /**
     82              * @return array{list<SentPacket>, list<SentPacket>}
     83              */
+    84   507x      public function acked(Space $space, Ack $ack, int $now, bool $handshakeConfirmed): array
     85             {
+    86   507x          $name = $space->name;
     87
+    88   507x          if (!isset($this->largestSent[$name]) || $ack->largest > $this->largestSent[$name]) {
+    89     3x              throw new ProtocolError(TransportError::ProtocolViolation, \sprintf('The peer acknowledged packet %d in the %s space, which we never sent; close the connection with PROTOCOL_VIOLATION.', $ack->largest, $name), null === $ack->ecn ? 0x02 : 0x03);
     90                 }
     91
+    92   504x          $this->largestAcked[$name] = max($this->largestAcked[$name] ?? $ack->largest, $ack->largest);
     93
+    94   504x          if (Space::Handshake === $space) {
+    95   396x              $this->handshakeAcked = true;
     96                 }
     97
+    98   504x          $acked = $this->removeAcked($name, $ack->ranges);
+    99   504x          if ([] === $acked) {
+   100     4x              return [[], []];
    101                 }
    102
+   103   504x          $newest = $acked[\count($acked) - 1];
+   104   504x          if ($newest->number === $ack->largest && array_any($acked, static fn(SentPacket $packet): bool => $packet->ackEliciting)) {
+   105   502x              $this->rtt->sample(min($now - $newest->timeSent, self::MAX_RTT), $this->ackDelay($space, $ack->delay), $handshakeConfirmed, $this->maxAckDelayNs);
+   106   502x              $this->firstSampleAt ??= $now;
    107                 }
    108
+   109   504x          $lost = $this->detectLost($name, $now);
+   110   504x          $this->lose($lost, $now);
+   111   504x          $this->cc->acked($acked);
    112
+   113   504x          if ($this->handshakeAcked || $handshakeConfirmed) {
+   114   419x              $this->ptoCount = 0;
    115                 }
    116
+   117   504x          $this->armedAt = $now;
    118
+   119   504x          return [$acked, $lost];
    120             }
    121
+   122   509x      public function timer(bool $handshakeConfirmed): ?int
    123             {
+   124   509x          [$lossTime] = $this->earliestLoss();
+   125   509x          if (null !== $lossTime) {
+   126    10x              return $lossTime;
    127                 }
    128
+   129   505x          if (0 === array_sum($this->ackElicitingInFlight) && ($this->handshakeAcked || $handshakeConfirmed)) {
+   130   380x              return null;
    131                 }
    132
+   133   504x          return $this->probe($handshakeConfirmed)[0];
    134             }
    135
    136             /**
    137              * @return array{list<SentPacket>, int, ?Space}
    138              */
+   139   460x      public function timeout(int $now, bool $handshakeConfirmed, bool $hasHandshakeKeys): array
    140             {
+   141   460x          [$lossTime, $lossSpace] = $this->earliestLoss();
+   142   460x          if (null !== $lossTime) {
+   143     7x              if ($lossTime > $now) {
+   144     6x                  return [[], 0, null];
    145                     }
    146
+   147     5x              $lost = $this->detectLost($lossSpace, $now);
+   148     5x              $this->lose($lost, $now);
+   149     5x              $this->armedAt = $now;
    150
+   151     5x              return [$lost, 0, null];
    152                 }
    153
+   154   459x          $at = $this->timer($handshakeConfirmed);
+   155   459x          if (null === $at || $at > $now) {
+   156   440x              return [[], 0, null];
    157                 }
    158
+   159    72x          [, $space] = $this->probe($handshakeConfirmed);
+   160    72x          ++$this->ptoCount;
+   161    72x          $this->armedAt = $now;
    162
+   163    72x          if (null === $space) {
+   164     5x              return [[], 1, $hasHandshakeKeys ? Space::Handshake : Space::Initial];
    165                 }
    166
+   167    70x          return [[], self::PROBES, $space];
    168             }
    169
+   170   450x      public function discard(Space $space): void
    171             {
+   172   450x          $name = $space->name;
+   173   450x          $this->cc->discard(array_values($this->sent[$name]));
+   174   450x          $this->sent[$name] = [];
+   175   450x          $this->ackElicitingInFlight[$name] = 0;
+   176   450x          unset($this->lossTime[$name], $this->lastAckEliciting[$name]);
+   177   450x          $this->ptoCount = 0;
    178             }
    179
+   180    60x      public function oldest(Space $space): ?SentPacket
    181             {
+   182    60x          return array_find($this->sent[$space->name], static fn(SentPacket $packet): bool => $packet->ackEliciting && $packet->inFlight);
    183             }
    184
+   185     1x      public function tracked(): int
    186             {
+   187     1x          return array_sum(array_map(\count(...), $this->sent));
    188             }
    189
+   190   502x      public function pto(): int
    191             {
+   192   502x          return $this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY) + $this->maxAckDelayNs;
    193             }
    194
+   195     9x      public function ptoCount(): int
    196             {
+   197     9x          return $this->ptoCount;
    198             }
    199
    200             /**
    201              * @param list<array{int, int}> $ranges
    202              * @return list<SentPacket>
    203              */
+   204   504x      private function removeAcked(string $space, array $ranges): array
    205             {
+   206   504x          $ascending = array_reverse($ranges);
+   207   504x          $count = \count($ascending);
+   208   504x          $index = 0;
+   209   504x          $acked = [];
    210
+   211   504x          foreach ($this->sent[$space] as $number => $packet) {
+   212   504x              while ($index < $count && $ascending[$index][1] < $number) {
+   213   304x                  ++$index;
    214                     }
    215
+   216   504x              if ($index === $count) {
+   217   300x                  break;
    218                     }
    219
+   220   504x              if ($number >= $ascending[$index][0]) {
+   221   504x                  $acked[] = $this->remove($packet);
    222                     }
    223                 }
    224
+   225   504x          return $acked;
    226             }
    227
    228             /**
    229              * @return list<SentPacket>
    230              */
+   231   504x      private function detectLost(string $space, int $now): array
    232             {
+   233   504x          unset($this->lossTime[$space]);
+   234   504x          $largest = $this->largestAcked[$space] ?? -1;
+   235   504x          $delay = max(intdiv(9 * max($this->rtt->latest(), $this->rtt->smoothed()), 8), self::GRANULARITY);
+   236   504x          $lostBefore = $now - $delay;
+   237   504x          $lost = [];
    238
+   239   504x          foreach ($this->sent[$space] as $number => $packet) {
+   240   317x              if ($number > $largest) {
+   241   300x                  break;
    242                     }
    243
+   244    45x              if ($packet->timeSent <= $lostBefore || $largest >= $number + self::PACKET_THRESHOLD) {
+   245    39x                  $lost[] = $this->remove($packet);
    246
+   247    39x                  continue;
    248                     }
    249
+   250    15x              $this->lossTime[$space] = min($this->lossTime[$space] ?? PHP_INT_MAX, $packet->timeSent + $delay);
    251                 }
    252
+   253   504x          return $lost;
    254             }
    255
+   256   504x      private function remove(SentPacket $packet): SentPacket
    257             {
+   258   504x          $space = $packet->space->name;
+   259   504x          unset($this->sent[$space][$packet->number]);
    260
+   261   504x          if ($packet->ackEliciting && $packet->inFlight) {
+   262   503x              --$this->ackElicitingInFlight[$space];
    263                 }
    264
+   265   504x          return $packet;
    266             }
    267
    268             /**
    269              * @param list<SentPacket> $lost
    270              */
+   271   504x      private function lose(array $lost, int $now): void
    272             {
+   273   504x          if ([] !== $lost) {
+   274    39x              $this->cc->lost($lost, $now, $this->persistent($lost));
    275                 }
    276             }
    277
    278             /**
    279              * @param list<SentPacket> $lost
    280              */
+   281    39x      private function persistent(array $lost): bool
    282             {
+   283    39x          if (null === $this->firstSampleAt) {
+   284     1x              return false;
    285                 }
    286
+   287    38x          $duration = ($this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY) + $this->maxAckDelayNs) * self::PERSISTENT_CONGESTION_THRESHOLD;
+   288    38x          $start = null;
+   289    38x          $previous = null;
    290
+   291    38x          foreach ($lost as $packet) {
+   292    38x              if ($packet->timeSent <= $this->firstSampleAt) {
+   293    18x                  continue;
    294                     }
    295
+   296    23x              if (null !== $previous && $packet->number !== $previous + 1) {
+   297     3x                  $start = null;
    298                     }
    299
+   300    23x              $previous = $packet->number;
    301
+   302    23x              if (!$packet->ackEliciting) {
+   303     4x                  continue;
    304                     }
    305
+   306    23x              $start ??= $packet->timeSent;
    307
+   308    23x              if ($packet->timeSent - $start > $duration) {
+   309     1x                  return true;
    310                     }
    311                 }
    312
+   313    37x          return false;
    314             }
    315
    316             /**
    317              * @return array{?int, string}
    318              */
+   319   509x      private function earliestLoss(): array
    320             {
+   321   509x          $time = null;
+   322   509x          $space = Space::Initial->name;
    323
+   324   509x          foreach ($this->lossTime as $candidate => $at) {
+   325    11x              if (null === $time || $at < $time) {
+   326    11x                  $time = $at;
+   327    11x                  $space = $candidate;
    328                     }
    329                 }
    330
+   331   509x          return [$time, $space];
    332             }
    333
    334             /**
    335              * @return array{?int, ?Space}
    336              */
+   337   504x      private function probe(bool $handshakeConfirmed): array
    338             {
+   339   504x          $backoff = 1 << min($this->ptoCount, self::MAX_BACKOFF_EXPONENT);
+   340   504x          $duration = ($this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY)) * $backoff;
    341
+   342   504x          if (0 === array_sum($this->ackElicitingInFlight)) {
+   343   434x              return [null === $this->armedAt ? null : $this->armedAt + $duration, null];
    344                 }
    345
+   346   504x          $time = null;
+   347   504x          $space = null;
    348
+   349   504x          foreach (Space::cases() as $candidate) {
+   350   504x              if (0 === $this->ackElicitingInFlight[$candidate->name]) {
+   351   503x                  continue;
    352                     }
    353
+   354   504x              if (Space::Application === $candidate) {
+   355   344x                  if (!$handshakeConfirmed) {
+   356   284x                      break;
    357                         }
    358
+   359   232x                  $duration += $this->maxAckDelayNs * $backoff;
    360                     }
    361
+   362   504x              $at = ($this->lastAckEliciting[$candidate->name] ?? 0) + $duration;
+   363   504x              if (null === $time || $at < $time) {
+   364   504x                  $time = $at;
+   365   504x                  $space = $candidate;
    366                     }
    367                 }
    368
+   369   504x          return [$time, $space];
    370             }
    371
+   372   502x      private function ackDelay(Space $space, int $delay): int
    373             {
+   374   502x          if (Space::Initial === $space) {
+   375   473x              return 0;
    376                 }
    377
+   378   420x          if ($delay > intdiv(PHP_INT_MAX, 1_000) >> $this->ackDelayExponent) {
+   379     2x              return PHP_INT_MAX;
    380                 }
    381
+   382   420x          return ($delay << $this->ackDelayExponent) * 1_000;
    383             }
    384         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
