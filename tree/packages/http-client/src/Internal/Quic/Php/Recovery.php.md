[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Recovery.php`

# `packages/http-client/src/Internal/Quic/Php/Recovery.php`

**100.0%** of lines covered: 145 of 145.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4a5ccf33526c5fcd42569773039d4b91c673ebe/packages/http-client/src/Internal/Quic/Php/Recovery.php) at `b4a5ccf`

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
+    54   530x      public function __construct(private readonly Rtt $rtt, private readonly NewReno $cc, private int $maxAckDelayNs) {}
     55
+    56   431x      public function peerParameters(int $ackDelayExponent, int $maxAckDelayNs): void
     57             {
+    58   431x          $this->ackDelayExponent = $ackDelayExponent;
+    59   431x          $this->maxAckDelayNs = $maxAckDelayNs;
     60             }
     61
+    62   530x      public function sent(SentPacket $packet): void
     63             {
+    64   530x          $space = $packet->space->name;
+    65   530x          $this->sent[$space][$packet->number] = $packet;
+    66   530x          $this->largestSent[$space] = $packet->number;
     67
+    68   530x          if (!$packet->inFlight) {
+    69   451x              return;
     70                 }
     71
+    72   529x          if ($packet->ackEliciting) {
+    73   528x              $this->lastAckEliciting[$space] = $packet->timeSent;
+    74   528x              ++$this->ackElicitingInFlight[$space];
     75                 }
     76
+    77   529x          $this->cc->sent($packet);
+    78   529x          $this->armedAt = $packet->timeSent;
     79             }
     80
     81             /**
     82              * @return array{list<SentPacket>, list<SentPacket>}
     83              */
+    84   487x      public function acked(Space $space, Ack $ack, int $now, bool $handshakeConfirmed): array
     85             {
+    86   487x          $name = $space->name;
     87
+    88   487x          if (!isset($this->largestSent[$name]) || $ack->largest > $this->largestSent[$name]) {
+    89     3x              throw new ProtocolError(TransportError::ProtocolViolation, \sprintf('The peer acknowledged packet %d in the %s space, which we never sent; close the connection with PROTOCOL_VIOLATION.', $ack->largest, $name), null === $ack->ecn ? 0x02 : 0x03);
     90                 }
     91
+    92   484x          $this->largestAcked[$name] = max($this->largestAcked[$name] ?? $ack->largest, $ack->largest);
     93
+    94   484x          if (Space::Handshake === $space) {
+    95   379x              $this->handshakeAcked = true;
     96                 }
     97
+    98   484x          $acked = $this->removeAcked($name, $ack->ranges);
+    99   484x          if ([] === $acked) {
+   100     4x              return [[], []];
    101                 }
    102
+   103   484x          $newest = $acked[\count($acked) - 1];
+   104   484x          if ($newest->number === $ack->largest && array_any($acked, static fn(SentPacket $packet): bool => $packet->ackEliciting)) {
+   105   482x              $this->rtt->sample(min($now - $newest->timeSent, self::MAX_RTT), $this->ackDelay($space, $ack->delay), $handshakeConfirmed, $this->maxAckDelayNs);
+   106   482x              $this->firstSampleAt ??= $now;
    107                 }
    108
+   109   484x          $lost = $this->detectLost($name, $now);
+   110   484x          $this->lose($lost, $now);
+   111   484x          $this->cc->acked($acked);
    112
+   113   484x          if ($this->handshakeAcked || $handshakeConfirmed) {
+   114   402x              $this->ptoCount = 0;
    115                 }
    116
+   117   484x          $this->armedAt = $now;
    118
+   119   484x          return [$acked, $lost];
    120             }
    121
+   122   492x      public function timer(bool $handshakeConfirmed): ?int
    123             {
+   124   492x          [$lossTime] = $this->earliestLoss();
+   125   492x          if (null !== $lossTime) {
+   126     9x              return $lossTime;
    127                 }
    128
+   129   488x          if (0 === array_sum($this->ackElicitingInFlight) && ($this->handshakeAcked || $handshakeConfirmed)) {
+   130   365x              return null;
    131                 }
    132
+   133   487x          return $this->probe($handshakeConfirmed)[0];
    134             }
    135
    136             /**
    137              * @return array{list<SentPacket>, int, ?Space}
    138              */
+   139   443x      public function timeout(int $now, bool $handshakeConfirmed, bool $hasHandshakeKeys): array
    140             {
+   141   443x          [$lossTime, $lossSpace] = $this->earliestLoss();
+   142   443x          if (null !== $lossTime) {
+   143     6x              if ($lossTime > $now) {
+   144     6x                  return [[], 0, null];
    145                     }
    146
+   147     4x              $lost = $this->detectLost($lossSpace, $now);
+   148     4x              $this->lose($lost, $now);
+   149     4x              $this->armedAt = $now;
    150
+   151     4x              return [$lost, 0, null];
    152                 }
    153
+   154   442x          $at = $this->timer($handshakeConfirmed);
+   155   442x          if (null === $at || $at > $now) {
+   156   423x              return [[], 0, null];
    157                 }
    158
+   159    66x          [, $space] = $this->probe($handshakeConfirmed);
+   160    66x          ++$this->ptoCount;
+   161    66x          $this->armedAt = $now;
    162
+   163    66x          if (null === $space) {
+   164     6x              return [[], 1, $hasHandshakeKeys ? Space::Handshake : Space::Initial];
    165                 }
    166
+   167    64x          return [[], self::PROBES, $space];
    168             }
    169
+   170   430x      public function discard(Space $space): void
    171             {
+   172   430x          $name = $space->name;
+   173   430x          $this->cc->discard(array_values($this->sent[$name]));
+   174   430x          $this->sent[$name] = [];
+   175   430x          $this->ackElicitingInFlight[$name] = 0;
+   176   430x          unset($this->lossTime[$name], $this->lastAckEliciting[$name]);
+   177   430x          $this->ptoCount = 0;
    178             }
    179
+   180    54x      public function oldest(Space $space): ?SentPacket
    181             {
+   182    54x          return array_find($this->sent[$space->name], static fn(SentPacket $packet): bool => $packet->ackEliciting && $packet->inFlight);
    183             }
    184
+   185     1x      public function tracked(): int
    186             {
+   187     1x          return array_sum(array_map(\count(...), $this->sent));
    188             }
    189
+   190   482x      public function pto(): int
    191             {
+   192   482x          return $this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY) + $this->maxAckDelayNs;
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
+   204   484x      private function removeAcked(string $space, array $ranges): array
    205             {
+   206   484x          $ascending = array_reverse($ranges);
+   207   484x          $count = \count($ascending);
+   208   484x          $index = 0;
+   209   484x          $acked = [];
    210
+   211   484x          foreach ($this->sent[$space] as $number => $packet) {
+   212   484x              while ($index < $count && $ascending[$index][1] < $number) {
+   213   289x                  ++$index;
    214                     }
    215
+   216   484x              if ($index === $count) {
+   217   286x                  break;
    218                     }
    219
+   220   484x              if ($number >= $ascending[$index][0]) {
+   221   484x                  $acked[] = $this->remove($packet);
    222                     }
    223                 }
    224
+   225   484x          return $acked;
    226             }
    227
    228             /**
    229              * @return list<SentPacket>
    230              */
+   231   484x      private function detectLost(string $space, int $now): array
    232             {
+   233   484x          unset($this->lossTime[$space]);
+   234   484x          $largest = $this->largestAcked[$space] ?? -1;
+   235   484x          $delay = max(intdiv(9 * max($this->rtt->latest(), $this->rtt->smoothed()), 8), self::GRANULARITY);
+   236   484x          $lostBefore = $now - $delay;
+   237   484x          $lost = [];
    238
+   239   484x          foreach ($this->sent[$space] as $number => $packet) {
+   240   302x              if ($number > $largest) {
+   241   286x                  break;
    242                     }
    243
+   244    44x              if ($packet->timeSent <= $lostBefore || $largest >= $number + self::PACKET_THRESHOLD) {
+   245    39x                  $lost[] = $this->remove($packet);
    246
+   247    39x                  continue;
    248                     }
    249
+   250    13x              $this->lossTime[$space] = min($this->lossTime[$space] ?? PHP_INT_MAX, $packet->timeSent + $delay);
    251                 }
    252
+   253   484x          return $lost;
    254             }
    255
+   256   484x      private function remove(SentPacket $packet): SentPacket
    257             {
+   258   484x          $space = $packet->space->name;
+   259   484x          unset($this->sent[$space][$packet->number]);
    260
+   261   484x          if ($packet->ackEliciting && $packet->inFlight) {
+   262   483x              --$this->ackElicitingInFlight[$space];
    263                 }
    264
+   265   484x          return $packet;
    266             }
    267
    268             /**
    269              * @param list<SentPacket> $lost
    270              */
+   271   484x      private function lose(array $lost, int $now): void
    272             {
+   273   484x          if ([] !== $lost) {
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
+   319   492x      private function earliestLoss(): array
    320             {
+   321   492x          $time = null;
+   322   492x          $space = Space::Initial->name;
    323
+   324   492x          foreach ($this->lossTime as $candidate => $at) {
+   325    10x              if (null === $time || $at < $time) {
+   326    10x                  $time = $at;
+   327    10x                  $space = $candidate;
    328                     }
    329                 }
    330
+   331   492x          return [$time, $space];
    332             }
    333
    334             /**
    335              * @return array{?int, ?Space}
    336              */
+   337   487x      private function probe(bool $handshakeConfirmed): array
    338             {
+   339   487x          $backoff = 1 << min($this->ptoCount, self::MAX_BACKOFF_EXPONENT);
+   340   487x          $duration = ($this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY)) * $backoff;
    341
+   342   487x          if (0 === array_sum($this->ackElicitingInFlight)) {
+   343   418x              return [null === $this->armedAt ? null : $this->armedAt + $duration, null];
    344                 }
    345
+   346   487x          $time = null;
+   347   487x          $space = null;
    348
+   349   487x          foreach (Space::cases() as $candidate) {
+   350   487x              if (0 === $this->ackElicitingInFlight[$candidate->name]) {
+   351   486x                  continue;
    352                     }
    353
+   354   487x              if (Space::Application === $candidate) {
+   355   328x                  if (!$handshakeConfirmed) {
+   356   270x                      break;
    357                         }
    358
+   359   137x                  $duration += $this->maxAckDelayNs * $backoff;
    360                     }
    361
+   362   487x              $at = ($this->lastAckEliciting[$candidate->name] ?? 0) + $duration;
+   363   487x              if (null === $time || $at < $time) {
+   364   487x                  $time = $at;
+   365   487x                  $space = $candidate;
    366                     }
    367                 }
    368
+   369   487x          return [$time, $space];
    370             }
    371
+   372   482x      private function ackDelay(Space $space, int $delay): int
    373             {
+   374   482x          if (Space::Initial === $space) {
+   375   454x              return 0;
    376                 }
    377
+   378   403x          if ($delay > intdiv(PHP_INT_MAX, 1_000) >> $this->ackDelayExponent) {
+   379     2x              return PHP_INT_MAX;
    380                 }
    381
+   382   403x          return ($delay << $this->ackDelayExponent) * 1_000;
    383             }
    384         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
