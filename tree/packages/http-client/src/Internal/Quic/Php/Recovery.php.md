[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Recovery.php`

# `packages/http-client/src/Internal/Quic/Php/Recovery.php`

**100.0%** of lines covered: 145 of 145.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2e57b8f47287ff331e2ac1d698e872b280f976ef/packages/http-client/src/Internal/Quic/Php/Recovery.php) at `2e57b8f`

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
+    54   590x      public function __construct(private readonly Rtt $rtt, private readonly NewReno $cc, private int $maxAckDelayNs) {}
     55
+    56   477x      public function peerParameters(int $ackDelayExponent, int $maxAckDelayNs): void
     57             {
+    58   477x          $this->ackDelayExponent = $ackDelayExponent;
+    59   477x          $this->maxAckDelayNs = $maxAckDelayNs;
     60             }
     61
+    62   590x      public function sent(SentPacket $packet): void
     63             {
+    64   590x          $space = $packet->space->name;
+    65   590x          $this->sent[$space][$packet->number] = $packet;
+    66   590x          $this->largestSent[$space] = $packet->number;
     67
+    68   590x          if (!$packet->inFlight) {
+    69   500x              return;
     70                 }
     71
+    72   589x          if ($packet->ackEliciting) {
+    73   588x              $this->lastAckEliciting[$space] = $packet->timeSent;
+    74   588x              ++$this->ackElicitingInFlight[$space];
     75                 }
     76
+    77   589x          $this->cc->sent($packet);
+    78   589x          $this->armedAt = $packet->timeSent;
     79             }
     80
     81             /**
     82              * @return array{list<SentPacket>, list<SentPacket>}
     83              */
+    84   536x      public function acked(Space $space, Ack $ack, int $now, bool $handshakeConfirmed): array
     85             {
+    86   536x          $name = $space->name;
     87
+    88   536x          if (!isset($this->largestSent[$name]) || $ack->largest > $this->largestSent[$name]) {
+    89     3x              throw new ProtocolError(TransportError::ProtocolViolation, \sprintf('The peer acknowledged packet %d in the %s space, which we never sent; close the connection with PROTOCOL_VIOLATION.', $ack->largest, $name), null === $ack->ecn ? 0x02 : 0x03);
     90                 }
     91
+    92   533x          $this->largestAcked[$name] = max($this->largestAcked[$name] ?? $ack->largest, $ack->largest);
     93
+    94   533x          if (Space::Handshake === $space) {
+    95   421x              $this->handshakeAcked = true;
     96                 }
     97
+    98   533x          $acked = $this->removeAcked($name, $ack->ranges);
+    99   533x          if ([] === $acked) {
+   100     4x              return [[], []];
    101                 }
    102
+   103   533x          $newest = $acked[\count($acked) - 1];
+   104   533x          if ($newest->number === $ack->largest && array_any($acked, static fn(SentPacket $packet): bool => $packet->ackEliciting)) {
+   105   531x              $this->rtt->sample(min($now - $newest->timeSent, self::MAX_RTT), $this->ackDelay($space, $ack->delay), $handshakeConfirmed, $this->maxAckDelayNs);
+   106   531x              $this->firstSampleAt ??= $now;
    107                 }
    108
+   109   533x          $lost = $this->detectLost($name, $now);
+   110   533x          $this->lose($lost, $now);
+   111   533x          $this->cc->acked($acked);
    112
+   113   533x          if ($this->handshakeAcked || $handshakeConfirmed) {
+   114   444x              $this->ptoCount = 0;
    115                 }
    116
+   117   533x          $this->armedAt = $now;
    118
+   119   533x          return [$acked, $lost];
    120             }
    121
+   122   545x      public function timer(bool $handshakeConfirmed): ?int
    123             {
+   124   545x          [$lossTime] = $this->earliestLoss();
+   125   545x          if (null !== $lossTime) {
+   126    10x              return $lossTime;
    127                 }
    128
+   129   541x          if (0 === array_sum($this->ackElicitingInFlight) && ($this->handshakeAcked || $handshakeConfirmed)) {
+   130   403x              return null;
    131                 }
    132
+   133   540x          return $this->probe($handshakeConfirmed)[0];
    134             }
    135
    136             /**
    137              * @return array{list<SentPacket>, int, ?Space}
    138              */
+   139   491x      public function timeout(int $now, bool $handshakeConfirmed, bool $hasHandshakeKeys): array
    140             {
+   141   491x          [$lossTime, $lossSpace] = $this->earliestLoss();
+   142   491x          if (null !== $lossTime) {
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
+   154   490x          $at = $this->timer($handshakeConfirmed);
+   155   490x          if (null === $at || $at > $now) {
+   156   466x              return [[], 0, null];
    157                 }
    158
+   159    82x          [, $space] = $this->probe($handshakeConfirmed);
+   160    82x          ++$this->ptoCount;
+   161    82x          $this->armedAt = $now;
    162
+   163    82x          if (null === $space) {
+   164     5x              return [[], 1, $hasHandshakeKeys ? Space::Handshake : Space::Initial];
    165                 }
    166
+   167    80x          return [[], self::PROBES, $space];
    168             }
    169
+   170   476x      public function discard(Space $space): void
    171             {
+   172   476x          $name = $space->name;
+   173   476x          $this->cc->discard(array_values($this->sent[$name]));
+   174   476x          $this->sent[$name] = [];
+   175   476x          $this->ackElicitingInFlight[$name] = 0;
+   176   476x          unset($this->lossTime[$name], $this->lastAckEliciting[$name]);
+   177   476x          $this->ptoCount = 0;
    178             }
    179
+   180    70x      public function oldest(Space $space): ?SentPacket
    181             {
+   182    70x          return array_find($this->sent[$space->name], static fn(SentPacket $packet): bool => $packet->ackEliciting && $packet->inFlight);
    183             }
    184
+   185     1x      public function tracked(): int
    186             {
+   187     1x          return array_sum(array_map(\count(...), $this->sent));
    188             }
    189
+   190   541x      public function pto(): int
    191             {
+   192   541x          return $this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY) + $this->maxAckDelayNs;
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
+   204   533x      private function removeAcked(string $space, array $ranges): array
    205             {
+   206   533x          $ascending = array_reverse($ranges);
+   207   533x          $count = \count($ascending);
+   208   533x          $index = 0;
+   209   533x          $acked = [];
    210
+   211   533x          foreach ($this->sent[$space] as $number => $packet) {
+   212   533x              while ($index < $count && $ascending[$index][1] < $number) {
+   213   318x                  ++$index;
    214                     }
    215
+   216   533x              if ($index === $count) {
+   217   314x                  break;
    218                     }
    219
+   220   533x              if ($number >= $ascending[$index][0]) {
+   221   533x                  $acked[] = $this->remove($packet);
    222                     }
    223                 }
    224
+   225   533x          return $acked;
    226             }
    227
    228             /**
    229              * @return list<SentPacket>
    230              */
+   231   533x      private function detectLost(string $space, int $now): array
    232             {
+   233   533x          unset($this->lossTime[$space]);
+   234   533x          $largest = $this->largestAcked[$space] ?? -1;
+   235   533x          $delay = max(intdiv(9 * max($this->rtt->latest(), $this->rtt->smoothed()), 8), self::GRANULARITY);
+   236   533x          $lostBefore = $now - $delay;
+   237   533x          $lost = [];
    238
+   239   533x          foreach ($this->sent[$space] as $number => $packet) {
+   240   331x              if ($number > $largest) {
+   241   314x                  break;
    242                     }
    243
+   244    48x              if ($packet->timeSent <= $lostBefore || $largest >= $number + self::PACKET_THRESHOLD) {
+   245    42x                  $lost[] = $this->remove($packet);
    246
+   247    42x                  continue;
    248                     }
    249
+   250    15x              $this->lossTime[$space] = min($this->lossTime[$space] ?? PHP_INT_MAX, $packet->timeSent + $delay);
    251                 }
    252
+   253   533x          return $lost;
    254             }
    255
+   256   533x      private function remove(SentPacket $packet): SentPacket
    257             {
+   258   533x          $space = $packet->space->name;
+   259   533x          unset($this->sent[$space][$packet->number]);
    260
+   261   533x          if ($packet->ackEliciting && $packet->inFlight) {
+   262   532x              --$this->ackElicitingInFlight[$space];
    263                 }
    264
+   265   533x          return $packet;
    266             }
    267
    268             /**
    269              * @param list<SentPacket> $lost
    270              */
+   271   533x      private function lose(array $lost, int $now): void
    272             {
+   273   533x          if ([] !== $lost) {
+   274    42x              $this->cc->lost($lost, $now, $this->persistent($lost));
    275                 }
    276             }
    277
    278             /**
    279              * @param list<SentPacket> $lost
    280              */
+   281    42x      private function persistent(array $lost): bool
    282             {
+   283    42x          if (null === $this->firstSampleAt) {
+   284     1x              return false;
    285                 }
    286
+   287    41x          $duration = ($this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY) + $this->maxAckDelayNs) * self::PERSISTENT_CONGESTION_THRESHOLD;
+   288    41x          $start = null;
+   289    41x          $previous = null;
    290
+   291    41x          foreach ($lost as $packet) {
+   292    41x              if ($packet->timeSent <= $this->firstSampleAt) {
+   293    18x                  continue;
    294                     }
    295
+   296    26x              if (null !== $previous && $packet->number !== $previous + 1) {
+   297     3x                  $start = null;
    298                     }
    299
+   300    26x              $previous = $packet->number;
    301
+   302    26x              if (!$packet->ackEliciting) {
+   303     4x                  continue;
    304                     }
    305
+   306    26x              $start ??= $packet->timeSent;
    307
+   308    26x              if ($packet->timeSent - $start > $duration) {
+   309     1x                  return true;
    310                     }
    311                 }
    312
+   313    40x          return false;
    314             }
    315
    316             /**
    317              * @return array{?int, string}
    318              */
+   319   545x      private function earliestLoss(): array
    320             {
+   321   545x          $time = null;
+   322   545x          $space = Space::Initial->name;
    323
+   324   545x          foreach ($this->lossTime as $candidate => $at) {
+   325    11x              if (null === $time || $at < $time) {
+   326    11x                  $time = $at;
+   327    11x                  $space = $candidate;
    328                     }
    329                 }
    330
+   331   545x          return [$time, $space];
    332             }
    333
    334             /**
    335              * @return array{?int, ?Space}
    336              */
+   337   540x      private function probe(bool $handshakeConfirmed): array
    338             {
+   339   540x          $backoff = 1 << min($this->ptoCount, self::MAX_BACKOFF_EXPONENT);
+   340   540x          $duration = ($this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY)) * $backoff;
    341
+   342   540x          if (0 === array_sum($this->ackElicitingInFlight)) {
+   343   460x              return [null === $this->armedAt ? null : $this->armedAt + $duration, null];
    344                 }
    345
+   346   540x          $time = null;
+   347   540x          $space = null;
    348
+   349   540x          foreach (Space::cases() as $candidate) {
+   350   540x              if (0 === $this->ackElicitingInFlight[$candidate->name]) {
+   351   539x                  continue;
    352                     }
    353
+   354   540x              if (Space::Application === $candidate) {
+   355   365x                  if (!$handshakeConfirmed) {
+   356   293x                      break;
    357                         }
    358
+   359   236x                  $duration += $this->maxAckDelayNs * $backoff;
    360                     }
    361
+   362   540x              $at = ($this->lastAckEliciting[$candidate->name] ?? 0) + $duration;
+   363   540x              if (null === $time || $at < $time) {
+   364   540x                  $time = $at;
+   365   540x                  $space = $candidate;
    366                     }
    367                 }
    368
+   369   540x          return [$time, $space];
    370             }
    371
+   372   531x      private function ackDelay(Space $space, int $delay): int
    373             {
+   374   531x          if (Space::Initial === $space) {
+   375   502x              return 0;
    376                 }
    377
+   378   445x          if ($delay > intdiv(PHP_INT_MAX, 1_000) >> $this->ackDelayExponent) {
+   379     2x              return PHP_INT_MAX;
    380                 }
    381
+   382   445x          return ($delay << $this->ackDelayExponent) * 1_000;
    383             }
    384         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
