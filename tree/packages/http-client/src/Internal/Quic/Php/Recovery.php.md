[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Recovery.php`

# `packages/http-client/src/Internal/Quic/Php/Recovery.php`

**100.0%** of lines covered: 144 of 144.

[View on GitHub](https://github.com/psr-components/psr-components/blob/41f66074262d33cb4528052ed64af98d2387a96e/packages/http-client/src/Internal/Quic/Php/Recovery.php) at `41f6607`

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
+    54   499x      public function __construct(private readonly Rtt $rtt, private readonly NewReno $cc, private int $maxAckDelayNs) {}
     55
+    56   403x      public function peerParameters(int $ackDelayExponent, int $maxAckDelayNs): void
     57             {
+    58   403x          $this->ackDelayExponent = $ackDelayExponent;
+    59   403x          $this->maxAckDelayNs = $maxAckDelayNs;
     60             }
     61
+    62   499x      public function sent(SentPacket $packet): void
     63             {
+    64   499x          $space = $packet->space->name;
+    65   499x          $this->sent[$space][$packet->number] = $packet;
+    66   499x          $this->largestSent[$space] = $packet->number;
     67
+    68   499x          if (!$packet->inFlight) {
+    69   423x              return;
     70                 }
     71
+    72   498x          if ($packet->ackEliciting) {
+    73   497x              $this->lastAckEliciting[$space] = $packet->timeSent;
+    74   497x              ++$this->ackElicitingInFlight[$space];
     75                 }
     76
+    77   498x          $this->cc->sent($packet);
+    78   498x          $this->armedAt = $packet->timeSent;
     79             }
     80
     81             /**
     82              * @return array{list<SentPacket>, list<SentPacket>}
     83              */
+    84   458x      public function acked(Space $space, Ack $ack, int $now, bool $handshakeConfirmed): array
     85             {
+    86   458x          $name = $space->name;
     87
+    88   458x          if (!isset($this->largestSent[$name]) || $ack->largest > $this->largestSent[$name]) {
+    89     3x              throw new ProtocolError(TransportError::ProtocolViolation, \sprintf('The peer acknowledged packet %d in the %s space, which we never sent; close the connection with PROTOCOL_VIOLATION.', $ack->largest, $name), null === $ack->ecn ? 0x02 : 0x03);
     90                 }
     91
+    92   455x          $this->largestAcked[$name] = max($this->largestAcked[$name] ?? $ack->largest, $ack->largest);
     93
+    94   455x          if (Space::Handshake === $space) {
+    95   358x              $this->handshakeAcked = true;
     96                 }
     97
+    98   455x          $acked = $this->removeAcked($name, $ack->ranges);
+    99   455x          if ([] === $acked) {
+   100     4x              return [[], []];
    101                 }
    102
+   103   455x          $newest = $acked[\count($acked) - 1];
+   104   455x          if ($newest->number === $ack->largest && array_any($acked, static fn(SentPacket $packet): bool => $packet->ackEliciting)) {
+   105   453x              $this->rtt->sample(min($now - $newest->timeSent, self::MAX_RTT), $this->ackDelay($space, $ack->delay), $handshakeConfirmed, $this->maxAckDelayNs);
+   106   453x              $this->firstSampleAt ??= $now;
    107                 }
    108
+   109   455x          $lost = $this->detectLost($name, $now);
+   110   455x          $this->lose($lost, $now);
+   111   455x          $this->cc->acked($acked);
    112
+   113   455x          if ($this->handshakeAcked || $handshakeConfirmed) {
+   114   381x              $this->ptoCount = 0;
    115                 }
    116
+   117   455x          $this->armedAt = $now;
    118
+   119   455x          return [$acked, $lost];
    120             }
    121
+   122   463x      public function timer(bool $handshakeConfirmed): ?int
    123             {
+   124   463x          [$lossTime] = $this->earliestLoss();
+   125   463x          if (null !== $lossTime) {
+   126    10x              return $lossTime;
    127                 }
    128
+   129   459x          if (0 === array_sum($this->ackElicitingInFlight) && ($this->handshakeAcked || $handshakeConfirmed)) {
+   130   344x              return null;
    131                 }
    132
+   133   458x          return $this->probe($handshakeConfirmed)[0];
    134             }
    135
    136             /**
    137              * @return array{list<SentPacket>, int, ?Space}
    138              */
+   139   416x      public function timeout(int $now, bool $handshakeConfirmed, bool $hasHandshakeKeys): array
    140             {
+   141   416x          [$lossTime, $lossSpace] = $this->earliestLoss();
+   142   416x          if (null !== $lossTime) {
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
+   154   415x          $at = $this->timer($handshakeConfirmed);
+   155   415x          if (null === $at || $at > $now) {
+   156   400x              return [[], 0, null];
    157                 }
    158
+   159    58x          [, $space] = $this->probe($handshakeConfirmed);
+   160    58x          ++$this->ptoCount;
+   161    58x          $this->armedAt = $now;
    162
+   163    58x          if (null === $space) {
+   164     6x              return [[], 1, $hasHandshakeKeys ? Space::Handshake : Space::Initial];
    165                 }
    166
+   167    56x          return [[], self::PROBES, $space];
    168             }
    169
+   170   402x      public function discard(Space $space): void
    171             {
+   172   402x          $name = $space->name;
+   173   402x          $this->cc->discard(array_values($this->sent[$name]));
+   174   402x          $this->sent[$name] = [];
+   175   402x          $this->ackElicitingInFlight[$name] = 0;
+   176   402x          unset($this->lossTime[$name], $this->lastAckEliciting[$name]);
+   177   402x          $this->ptoCount = 0;
    178             }
    179
+   180     1x      public function tracked(): int
    181             {
+   182     1x          return array_sum(array_map(\count(...), $this->sent));
    183             }
    184
+   185   451x      public function pto(): int
    186             {
+   187   451x          return $this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY) + $this->maxAckDelayNs;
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
+   199   455x      private function removeAcked(string $space, array $ranges): array
    200             {
+   201   455x          $ascending = array_reverse($ranges);
+   202   455x          $count = \count($ascending);
+   203   455x          $index = 0;
+   204   455x          $acked = [];
    205
+   206   455x          foreach ($this->sent[$space] as $number => $packet) {
+   207   455x              while ($index < $count && $ascending[$index][1] < $number) {
+   208   277x                  ++$index;
    209                     }
    210
+   211   455x              if ($index === $count) {
+   212   274x                  break;
    213                     }
    214
+   215   455x              if ($number >= $ascending[$index][0]) {
+   216   455x                  $acked[] = $this->remove($packet);
    217                     }
    218                 }
    219
+   220   455x          return $acked;
    221             }
    222
    223             /**
    224              * @return list<SentPacket>
    225              */
+   226   455x      private function detectLost(string $space, int $now): array
    227             {
+   228   455x          unset($this->lossTime[$space]);
+   229   455x          $largest = $this->largestAcked[$space] ?? -1;
+   230   455x          $delay = max(intdiv(9 * max($this->rtt->latest(), $this->rtt->smoothed()), 8), self::GRANULARITY);
+   231   455x          $lostBefore = $now - $delay;
+   232   455x          $lost = [];
    233
+   234   455x          foreach ($this->sent[$space] as $number => $packet) {
+   235   288x              if ($number > $largest) {
+   236   274x                  break;
    237                     }
    238
+   239    44x              if ($packet->timeSent <= $lostBefore || $largest >= $number + self::PACKET_THRESHOLD) {
+   240    39x                  $lost[] = $this->remove($packet);
    241
+   242    39x                  continue;
    243                     }
    244
+   245    13x              $this->lossTime[$space] = min($this->lossTime[$space] ?? PHP_INT_MAX, $packet->timeSent + $delay);
    246                 }
    247
+   248   455x          return $lost;
    249             }
    250
+   251   455x      private function remove(SentPacket $packet): SentPacket
    252             {
+   253   455x          $space = $packet->space->name;
+   254   455x          unset($this->sent[$space][$packet->number]);
    255
+   256   455x          if ($packet->ackEliciting && $packet->inFlight) {
+   257   454x              --$this->ackElicitingInFlight[$space];
    258                 }
    259
+   260   455x          return $packet;
    261             }
    262
    263             /**
    264              * @param list<SentPacket> $lost
    265              */
+   266   455x      private function lose(array $lost, int $now): void
    267             {
+   268   455x          if ([] !== $lost) {
+   269    39x              $this->cc->lost($lost, $now, $this->persistent($lost));
    270                 }
    271             }
    272
    273             /**
    274              * @param list<SentPacket> $lost
    275              */
+   276    39x      private function persistent(array $lost): bool
    277             {
+   278    39x          if (null === $this->firstSampleAt) {
+   279     1x              return false;
    280                 }
    281
+   282    38x          $duration = ($this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY) + $this->maxAckDelayNs) * self::PERSISTENT_CONGESTION_THRESHOLD;
+   283    38x          $start = null;
+   284    38x          $previous = null;
    285
+   286    38x          foreach ($lost as $packet) {
+   287    38x              if ($packet->timeSent <= $this->firstSampleAt) {
+   288    18x                  continue;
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
+   308    37x          return false;
    309             }
    310
    311             /**
    312              * @return array{?int, string}
    313              */
+   314   463x      private function earliestLoss(): array
    315             {
+   316   463x          $time = null;
+   317   463x          $space = Space::Initial->name;
    318
+   319   463x          foreach ($this->lossTime as $candidate => $at) {
+   320    11x              if (null === $time || $at < $time) {
+   321    11x                  $time = $at;
+   322    11x                  $space = $candidate;
    323                     }
    324                 }
    325
+   326   463x          return [$time, $space];
    327             }
    328
    329             /**
    330              * @return array{?int, ?Space}
    331              */
+   332   458x      private function probe(bool $handshakeConfirmed): array
    333             {
+   334   458x          $backoff = 1 << min($this->ptoCount, self::MAX_BACKOFF_EXPONENT);
+   335   458x          $duration = ($this->rtt->smoothed() + max(4 * $this->rtt->variance(), self::GRANULARITY)) * $backoff;
    336
+   337   458x          if (0 === array_sum($this->ackElicitingInFlight)) {
+   338   394x              return [null === $this->armedAt ? null : $this->armedAt + $duration, null];
    339                 }
    340
+   341   458x          $time = null;
+   342   458x          $space = null;
    343
+   344   458x          foreach (Space::cases() as $candidate) {
+   345   458x              if (0 === $this->ackElicitingInFlight[$candidate->name]) {
+   346   457x                  continue;
    347                     }
    348
+   349   458x              if (Space::Application === $candidate) {
+   350   306x                  if (!$handshakeConfirmed) {
+   351   256x                      break;
    352                         }
    353
+   354   196x                  $duration += $this->maxAckDelayNs * $backoff;
    355                     }
    356
+   357   458x              $at = ($this->lastAckEliciting[$candidate->name] ?? 0) + $duration;
+   358   458x              if (null === $time || $at < $time) {
+   359   458x                  $time = $at;
+   360   458x                  $space = $candidate;
    361                     }
    362                 }
    363
+   364   458x          return [$time, $space];
    365             }
    366
+   367   453x      private function ackDelay(Space $space, int $delay): int
    368             {
+   369   453x          if (Space::Initial === $space) {
+   370   425x              return 0;
    371                 }
    372
+   373   382x          if ($delay > intdiv(PHP_INT_MAX, 1_000) >> $this->ackDelayExponent) {
+   374     2x              return PHP_INT_MAX;
    375                 }
    376
+   377   382x          return ($delay << $this->ackDelayExponent) * 1_000;
    378             }
    379         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
