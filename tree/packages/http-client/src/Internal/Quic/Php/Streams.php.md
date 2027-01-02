[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Streams.php`

# `packages/http-client/src/Internal/Quic/Php/Streams.php`

**100.0%** of lines covered: 97 of 97.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/http-client/src/Internal/Quic/Php/Streams.php) at `b4c370c`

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
+    47   704x      public function __construct(private readonly Role $role, private readonly TransportParameters $local, private readonly TransportParameters $peer)
     48             {
+    49   704x          $this->sendData = new FlowCredit($peer->initialMaxData);
+    50   704x          $this->receiveData = new FlowCredit($local->initialMaxData);
+    51   704x          $this->opening = [new FlowCredit($peer->initialMaxStreamsBidi), new FlowCredit($peer->initialMaxStreamsUni)];
+    52   704x          $this->accepting = [new FlowCredit($local->initialMaxStreamsBidi), new FlowCredit($local->initialMaxStreamsUni)];
     53             }
     54
+    55   438x      public function openBidirectional(): ?int
     56             {
+    57   438x          return $this->open(self::BIDI);
     58             }
     59
+    60   293x      public function availableBidirectional(): int
     61             {
+    62   293x          return $this->opening[self::BIDI]->available();
     63             }
     64
+    65   335x      public function openUnidirectional(): ?int
     66             {
+    67   335x          return $this->open(self::UNI);
     68             }
     69
+    70   457x      public function send(int $id): ?SendStream
     71             {
+    72   457x          if ($this->role->initiated($id)) {
+    73   452x              $this->opened($id);
+    74    63x          } elseif (self::UNI === self::type($id)) {
+    75     1x              throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent MAX_STREAM_DATA or STOP_SENDING for stream %d, which only the peer sends on; close the connection.', $id));
     76                 } else {
+    77    62x              $this->accept($id);
     78                 }
     79
+    80   453x          return $this->sends[$id] ?? null;
     81             }
     82
+    83   454x      public function receive(int $id): ?ReceiveStream
     84             {
+    85   454x          if (!$this->role->initiated($id)) {
+    86   416x              $this->accept($id);
+    87   393x          } elseif (self::UNI === self::type($id)) {
+    88     4x              throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent STREAM, RESET_STREAM or STREAM_DATA_BLOCKED for stream %d, which only we send on; close the connection.', $id));
     89                 } else {
+    90   390x              $this->opened($id);
     91                 }
     92
+    93   447x          return $this->receives[$id] ?? null;
     94             }
     95
     96             /**
     97              * @return list<int>
     98              */
+    99   551x      public function incoming(): array
    100             {
+   101   551x          $incoming = $this->incoming;
+   102   551x          $this->incoming = [];
    103
+   104   551x          return $incoming;
    105             }
    106
+   107    22x      public function holds(int $id): bool
    108             {
+   109    22x          return isset($this->sends[$id]) || isset($this->receives[$id]);
    110             }
    111
+   112    24x      public function maxData(MaxData $frame): void
    113             {
+   114    24x          $this->sendData->raise($frame->maximum);
    115             }
    116
+   117    18x      public function maxStreams(MaxStreams $frame): void
    118             {
+   119    18x          $this->opening[$frame->bidi ? self::BIDI : self::UNI]->raise($frame->maximum);
    120             }
    121
+   122   436x      public function connectionData(int $bytes): void
    123             {
+   124   436x          if ($bytes > $this->receiveData->available()) {
+   125     2x              throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent stream data past the MAX_DATA %d we advertised; close the connection.', $this->receiveData->limit()));
    126                 }
    127
+   128   435x          $this->receiveData->consume($bytes);
    129             }
    130
    131             /**
    132              * @return list<MaxData|MaxStreamData|MaxStreams>
    133              */
+   134   633x      public function updates(): array
    135             {
+   136   633x          $frames = [];
+   137   633x          $consumed = $this->retired;
    138
+   139   633x          foreach ($this->receives as $stream) {
+   140   465x              $frame = $stream->update();
+   141   465x              if (null !== $frame) {
+   142    38x                  $frames[] = $frame;
    143                     }
+   144   465x              $consumed += $stream->consumed();
    145                 }
    146
+   147   633x          $maximum = $this->receiveData->advance($consumed, $this->local->initialMaxData);
+   148   633x          if (null !== $maximum) {
+   149    23x              $frames[] = new MaxData($maximum);
    150                 }
    151
+   152   633x          $this->release();
    153
+   154   633x          foreach ([self::BIDI => $this->local->initialMaxStreamsBidi, self::UNI => $this->local->initialMaxStreamsUni] as $type => $initial) {
+   155   633x              $maximum = $this->accepting[$type]->advance($this->closed[$type], $initial);
+   156   633x              if (null !== $maximum) {
+   157    10x                  $frames[] = new MaxStreams($maximum, self::BIDI === $type);
    158                     }
    159                 }
    160
+   161   633x          return $frames;
    162             }
    163
+   164   450x      public function known(int $id): bool
    165             {
+   166   450x          return $this->role->initiated($id) || $id >> 2 < $this->accepting[self::type($id)]->used();
    167             }
    168
+   169     9x      public function current(MaxData|MaxStreamData|MaxStreams $frame): MaxData|MaxStreamData|MaxStreams|null
    170             {
    171                 return match (true) {
+   172     9x              $frame instanceof MaxData => new MaxData($this->receiveData->limit()),
+   173     7x              $frame instanceof MaxStreams => new MaxStreams($this->accepting[$frame->bidi ? self::BIDI : self::UNI]->limit(), $frame->bidi),
+   174     9x              default => ($this->receives[$frame->streamId] ?? null)?->maximum(),
    175                 };
    176             }
    177
    178             /**
    179              * @return list<DataBlocked|StreamDataBlocked|StreamsBlocked>
    180              */
+   181   618x      public function blocked(): array
    182             {
+   183   618x          $frames = [];
    184
+   185   618x          $limit = $this->sendData->blocked();
+   186   618x          if (null !== $limit) {
+   187     4x              $frames[] = new DataBlocked($limit);
    188                 }
    189
+   190   618x          foreach ($this->sends as $stream) {
+   191   453x              $frame = $stream->blocked();
+   192   453x              if (null !== $frame) {
+   193    29x                  $frames[] = $frame;
    194                     }
    195                 }
    196
+   197   618x          foreach ([self::BIDI, self::UNI] as $type) {
+   198   618x              $limit = $this->opening[$type]->blocked();
+   199   618x              if (null !== $limit) {
+   200     9x                  $frames[] = new StreamsBlocked($limit, self::BIDI === $type);
    201                     }
    202                 }
    203
+   204   618x          return $frames;
    205             }
    206
+   207   471x      private function open(int $type): ?int
    208             {
+   209   471x          $credit = $this->opening[$type];
    210
+   211   471x          if (0 === $credit->want(1)) {
+   212     9x              return null;
    213                 }
    214
+   215   471x          $id = $credit->used() << 2 | $type << 1 | $this->role->value;
+   216   471x          $credit->consume(1);
+   217   471x          $this->create($id);
    218
+   219   471x          return $id;
    220             }
    221
+   222   417x      private function accept(int $id): void
    223             {
+   224   417x          $type = self::type($id);
+   225   417x          $credit = $this->accepting[$type];
    226
+   227   417x          if ($id >> 2 >= $credit->limit()) {
+   228     5x              throw new ProtocolError(TransportError::StreamLimitError, \sprintf('The peer opened stream %d, beyond the %d %s streams we allow; close the connection.', $id, $credit->limit(), self::BIDI === $type ? 'bidirectional' : 'unidirectional'));
    229                 }
    230
+   231   414x          for ($index = $credit->used(); $index <= $id >> 2; ++$index) {
+   232   414x              $opened = $index << 2 | $type << 1 | ($id & 1);
+   233   414x              $credit->consume(1);
+   234   414x              $this->create($opened);
+   235   414x              $this->incoming[] = $opened;
    236                 }
    237             }
    238
+   239   456x      private function opened(int $id): void
    240             {
+   241   456x          if ($id >> 2 >= $this->opening[self::type($id)]->used()) {
+   242     4x              throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent a frame for stream %d, which we have not opened; close the connection.', $id));
    243                 }
    244             }
    245
+   246   488x      private function create(int $id): void
    247             {
+   248   488x          $local = $this->role->initiated($id);
    249
+   250   488x          if (self::UNI === self::type($id)) {
+   251   369x              if ($local) {
+   252   335x                  $this->sends[$id] = new SendStream($id, $this->peer->initialMaxStreamDataUni, $this->sendData);
    253                     } else {
+   254   348x                  $this->receives[$id] = new ReceiveStream($id, $this->local->initialMaxStreamDataUni);
    255                     }
    256
+   257   369x              return;
    258                 }
    259
+   260   439x          $this->sends[$id] = new SendStream($id, $local ? $this->peer->initialMaxStreamDataBidiRemote : $this->peer->initialMaxStreamDataBidiLocal, $this->sendData);
+   261   439x          $this->receives[$id] = new ReceiveStream($id, $local ? $this->local->initialMaxStreamDataBidiLocal : $this->local->initialMaxStreamDataBidiRemote);
    262             }
    263
+   264   633x      private function release(): void
    265             {
+   266   633x          foreach (array_keys($this->sends + $this->receives) as $id) {
+   267   471x              $send = $this->sends[$id] ?? null;
+   268   471x              $receive = $this->receives[$id] ?? null;
    269
+   270   471x              if (($send !== null && !$send->done()) || ($receive !== null && !$receive->done())) {
+   271   466x                  continue;
    272                     }
    273
+   274   324x              $this->retired += $receive?->consumed() ?? 0;
+   275   324x              unset($this->sends[$id], $this->receives[$id]);
    276
+   277   324x              if (!$this->role->initiated($id)) {
+   278    45x                  ++$this->closed[self::type($id)];
    279                     }
    280                 }
    281             }
    282
    283             /**
    284              * @return 0|1
    285              */
+   286   494x      private static function type(int $id): int
    287             {
+   288   494x          return $id >> 1 & 1;
    289             }
    290         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
