[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Streams.php`

# `packages/http-client/src/Internal/Quic/Php/Streams.php`

**100.0%** of lines covered: 97 of 97.

[View on GitHub](https://github.com/psr-components/psr-components/blob/498f2cc857d4006fc2d07214ac7395068980c879/packages/http-client/src/Internal/Quic/Php/Streams.php) at `498f2cc`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#59 feat: run the PHP QUIC client in the QUIC Interop Runner](https://github.com/psr-components/psr-components/pull/59) |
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
      7         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\DataBlocked;
      8         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxData;
      9         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
     10         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreams;
     11         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamDataBlocked;
     12         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamsBlocked;
     13
     14         /**
     15          * @internal
     16          */
     17         final class Streams
     18         {
     19             private const int BIDI = 0;
     20
     21             private const int UNI = 1;
     22
     23             private readonly FlowCredit $sendData;
     24
     25             private readonly FlowCredit $receiveData;
     26
     27             /** @var array{FlowCredit, FlowCredit} */
     28             private readonly array $opening;
     29
     30             /** @var array{FlowCredit, FlowCredit} */
     31             private readonly array $accepting;
     32
     33             /** @var array{int, int} */
     34             private array $closed = [0, 0];
     35
     36             private int $retired = 0;
     37
     38             /** @var array<int, SendStream> */
     39             private array $sends = [];
     40
     41             /** @var array<int, ReceiveStream> */
     42             private array $receives = [];
     43
     44             /** @var list<int> */
     45             private array $incoming = [];
     46
+    47   618x      public function __construct(private readonly Role $role, private readonly TransportParameters $local, private readonly TransportParameters $peer)
     48             {
+    49   618x          $this->sendData = new FlowCredit($peer->initialMaxData);
+    50   618x          $this->receiveData = new FlowCredit($local->initialMaxData);
+    51   618x          $this->opening = [new FlowCredit($peer->initialMaxStreamsBidi), new FlowCredit($peer->initialMaxStreamsUni)];
+    52   618x          $this->accepting = [new FlowCredit($local->initialMaxStreamsBidi), new FlowCredit($local->initialMaxStreamsUni)];
     53             }
     54
+    55   405x      public function openBidirectional(): ?int
     56             {
+    57   405x          return $this->open(self::BIDI);
     58             }
     59
+    60   274x      public function availableBidirectional(): int
     61             {
+    62   274x          return $this->opening[self::BIDI]->available();
     63             }
     64
+    65   312x      public function openUnidirectional(): ?int
     66             {
+    67   312x          return $this->open(self::UNI);
     68             }
     69
+    70   419x      public function send(int $id): ?SendStream
     71             {
+    72   419x          if ($this->role->initiated($id)) {
+    73   414x              $this->opened($id);
+    74    56x          } elseif (self::UNI === self::type($id)) {
+    75     1x              throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent MAX_STREAM_DATA or STOP_SENDING for stream %d, which only the peer sends on; close the connection.', $id));
     76                 } else {
+    77    55x              $this->accept($id);
     78                 }
     79
+    80   415x          return $this->sends[$id] ?? null;
     81             }
     82
+    83   414x      public function receive(int $id): ?ReceiveStream
     84             {
+    85   414x          if (!$this->role->initiated($id)) {
+    86   380x              $this->accept($id);
+    87   362x          } elseif (self::UNI === self::type($id)) {
+    88     4x              throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent STREAM, RESET_STREAM or STREAM_DATA_BLOCKED for stream %d, which only we send on; close the connection.', $id));
     89                 } else {
+    90   359x              $this->opened($id);
     91                 }
     92
+    93   407x          return $this->receives[$id] ?? null;
     94             }
     95
     96             /**
     97              * @return list<int>
     98              */
+    99   496x      public function incoming(): array
    100             {
+   101   496x          $incoming = $this->incoming;
+   102   496x          $this->incoming = [];
    103
+   104   496x          return $incoming;
    105             }
    106
+   107    19x      public function holds(int $id): bool
    108             {
+   109    19x          return isset($this->sends[$id]) || isset($this->receives[$id]);
    110             }
    111
+   112    21x      public function maxData(MaxData $frame): void
    113             {
+   114    21x          $this->sendData->raise($frame->maximum);
    115             }
    116
+   117    15x      public function maxStreams(MaxStreams $frame): void
    118             {
+   119    15x          $this->opening[$frame->bidi ? self::BIDI : self::UNI]->raise($frame->maximum);
    120             }
    121
+   122   398x      public function connectionData(int $bytes): void
    123             {
+   124   398x          if ($bytes > $this->receiveData->available()) {
+   125     2x              throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent stream data past the MAX_DATA %d we advertised; close the connection.', $this->receiveData->limit()));
    126                 }
    127
+   128   397x          $this->receiveData->consume($bytes);
    129             }
    130
    131             /**
    132              * @return list<MaxData|MaxStreamData|MaxStreams>
    133              */
+   134   567x      public function updates(): array
    135             {
+   136   567x          $frames = [];
+   137   567x          $consumed = $this->retired;
    138
+   139   567x          foreach ($this->receives as $stream) {
+   140   423x              $frame = $stream->update();
+   141   423x              if (null !== $frame) {
+   142    37x                  $frames[] = $frame;
    143                     }
+   144   423x              $consumed += $stream->consumed();
    145                 }
    146
+   147   567x          $maximum = $this->receiveData->advance($consumed, $this->local->initialMaxData);
+   148   567x          if (null !== $maximum) {
+   149    22x              $frames[] = new MaxData($maximum);
    150                 }
    151
+   152   567x          $this->release();
    153
+   154   567x          foreach ([self::BIDI => $this->local->initialMaxStreamsBidi, self::UNI => $this->local->initialMaxStreamsUni] as $type => $initial) {
+   155   567x              $maximum = $this->accepting[$type]->advance($this->closed[$type], $initial);
+   156   567x              if (null !== $maximum) {
+   157     9x                  $frames[] = new MaxStreams($maximum, self::BIDI === $type);
    158                     }
    159                 }
    160
+   161   567x          return $frames;
    162             }
    163
+   164   413x      public function known(int $id): bool
    165             {
+   166   413x          return $this->role->initiated($id) || $id >> 2 < $this->accepting[self::type($id)]->used();
    167             }
    168
+   169     6x      public function current(MaxData|MaxStreamData|MaxStreams $frame): MaxData|MaxStreamData|MaxStreams|null
    170             {
    171                 return match (true) {
+   172     6x              $frame instanceof MaxData => new MaxData($this->receiveData->limit()),
+   173     4x              $frame instanceof MaxStreams => new MaxStreams($this->accepting[$frame->bidi ? self::BIDI : self::UNI]->limit(), $frame->bidi),
+   174     6x              default => ($this->receives[$frame->streamId] ?? null)?->maximum(),
    175                 };
    176             }
    177
    178             /**
    179              * @return list<DataBlocked|StreamDataBlocked|StreamsBlocked>
    180              */
+   181   557x      public function blocked(): array
    182             {
+   183   557x          $frames = [];
    184
+   185   557x          $limit = $this->sendData->blocked();
+   186   557x          if (null !== $limit) {
+   187     4x              $frames[] = new DataBlocked($limit);
    188                 }
    189
+   190   557x          foreach ($this->sends as $stream) {
+   191   415x              $frame = $stream->blocked();
+   192   415x              if (null !== $frame) {
+   193    29x                  $frames[] = $frame;
    194                     }
    195                 }
    196
+   197   557x          foreach ([self::BIDI, self::UNI] as $type) {
+   198   557x              $limit = $this->opening[$type]->blocked();
+   199   557x              if (null !== $limit) {
+   200     9x                  $frames[] = new StreamsBlocked($limit, self::BIDI === $type);
    201                     }
    202                 }
    203
+   204   557x          return $frames;
    205             }
    206
+   207   433x      private function open(int $type): ?int
    208             {
+   209   433x          $credit = $this->opening[$type];
    210
+   211   433x          if (0 === $credit->want(1)) {
+   212     9x              return null;
    213                 }
    214
+   215   433x          $id = $credit->used() << 2 | $type << 1 | $this->role->value;
+   216   433x          $credit->consume(1);
+   217   433x          $this->create($id);
    218
+   219   433x          return $id;
    220             }
    221
+   222   381x      private function accept(int $id): void
    223             {
+   224   381x          $type = self::type($id);
+   225   381x          $credit = $this->accepting[$type];
    226
+   227   381x          if ($id >> 2 >= $credit->limit()) {
+   228     5x              throw new ProtocolError(TransportError::StreamLimitError, \sprintf('The peer opened stream %d, beyond the %d %s streams we allow; close the connection.', $id, $credit->limit(), self::BIDI === $type ? 'bidirectional' : 'unidirectional'));
    229                 }
    230
+   231   378x          for ($index = $credit->used(); $index <= $id >> 2; ++$index) {
+   232   378x              $opened = $index << 2 | $type << 1 | ($id & 1);
+   233   378x              $credit->consume(1);
+   234   378x              $this->create($opened);
+   235   378x              $this->incoming[] = $opened;
    236                 }
    237             }
    238
+   239   418x      private function opened(int $id): void
    240             {
+   241   418x          if ($id >> 2 >= $this->opening[self::type($id)]->used()) {
+   242     4x              throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent a frame for stream %d, which we have not opened; close the connection.', $id));
    243                 }
    244             }
    245
+   246   444x      private function create(int $id): void
    247             {
+   248   444x          $local = $this->role->initiated($id);
    249
+   250   444x          if (self::UNI === self::type($id)) {
+   251   337x              if ($local) {
+   252   312x                  $this->sends[$id] = new SendStream($id, $this->peer->initialMaxStreamDataUni, $this->sendData);
    253                     } else {
+   254   319x                  $this->receives[$id] = new ReceiveStream($id, $this->local->initialMaxStreamDataUni);
    255                     }
    256
+   257   337x              return;
    258                 }
    259
+   260   406x          $this->sends[$id] = new SendStream($id, $local ? $this->peer->initialMaxStreamDataBidiRemote : $this->peer->initialMaxStreamDataBidiLocal, $this->sendData);
+   261   406x          $this->receives[$id] = new ReceiveStream($id, $local ? $this->local->initialMaxStreamDataBidiLocal : $this->local->initialMaxStreamDataBidiRemote);
    262             }
    263
+   264   567x      private function release(): void
    265             {
+   266   567x          foreach (array_keys($this->sends + $this->receives) as $id) {
+   267   427x              $send = $this->sends[$id] ?? null;
+   268   427x              $receive = $this->receives[$id] ?? null;
    269
+   270   427x              if (($send !== null && !$send->done()) || ($receive !== null && !$receive->done())) {
+   271   425x                  continue;
    272                     }
    273
+   274   304x              $this->retired += $receive?->consumed() ?? 0;
+   275   304x              unset($this->sends[$id], $this->receives[$id]);
    276
+   277   304x              if (!$this->role->initiated($id)) {
+   278    36x                  ++$this->closed[self::type($id)];
    279                     }
    280                 }
    281             }
    282
    283             /**
    284              * @return 0|1
    285              */
+   286   450x      private static function type(int $id): int
    287             {
+   288   450x          return $id >> 1 & 1;
    289             }
    290         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
