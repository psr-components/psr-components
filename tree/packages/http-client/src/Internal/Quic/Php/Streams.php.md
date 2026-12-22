[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Streams.php`

# `packages/http-client/src/Internal/Quic/Php/Streams.php`

**100.0%** of lines covered: 96 of 96.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/Quic/Php/Streams.php) at `9babd60`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    47   473x      public function __construct(private readonly Role $role, private readonly TransportParameters $local, private readonly TransportParameters $peer)
     48             {
+    49   473x          $this->sendData = new FlowCredit($peer->initialMaxData);
+    50   473x          $this->receiveData = new FlowCredit($local->initialMaxData);
+    51   473x          $this->opening = [new FlowCredit($peer->initialMaxStreamsBidi), new FlowCredit($peer->initialMaxStreamsUni)];
+    52   473x          $this->accepting = [new FlowCredit($local->initialMaxStreamsBidi), new FlowCredit($local->initialMaxStreamsUni)];
     53             }
     54
+    55   300x      public function openBidirectional(): ?int
     56             {
+    57   300x          return $this->open(self::BIDI);
     58             }
     59
+    60   231x      public function availableBidirectional(): int
     61             {
+    62   231x          return $this->opening[self::BIDI]->available();
     63             }
     64
+    65   262x      public function openUnidirectional(): ?int
     66             {
+    67   262x          return $this->open(self::UNI);
     68             }
     69
+    70   311x      public function send(int $id): ?SendStream
     71             {
+    72   311x          if ($this->role->initiated($id)) {
+    73   306x              $this->opened($id);
+    74    31x          } elseif (self::UNI === self::type($id)) {
+    75     1x              throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent MAX_STREAM_DATA or STOP_SENDING for stream %d, which only the peer sends on; close the connection.', $id));
     76                 } else {
+    77    30x              $this->accept($id);
     78                 }
     79
+    80   307x          return $this->sends[$id] ?? null;
     81             }
     82
+    83   311x      public function receive(int $id): ?ReceiveStream
     84             {
+    85   311x          if (!$this->role->initiated($id)) {
+    86   304x              $this->accept($id);
+    87   273x          } elseif (self::UNI === self::type($id)) {
+    88     3x              throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent STREAM, RESET_STREAM or STREAM_DATA_BLOCKED for stream %d, which only we send on; close the connection.', $id));
     89                 } else {
+    90   270x              $this->opened($id);
     91                 }
     92
+    93   305x          return $this->receives[$id] ?? null;
     94             }
     95
     96             /**
     97              * @return list<int>
     98              */
+    99   393x      public function incoming(): array
    100             {
+   101   393x          $incoming = $this->incoming;
+   102   393x          $this->incoming = [];
    103
+   104   393x          return $incoming;
    105             }
    106
+   107    17x      public function maxData(MaxData $frame): void
    108             {
+   109    17x          $this->sendData->raise($frame->maximum);
    110             }
    111
+   112     8x      public function maxStreams(MaxStreams $frame): void
    113             {
+   114     8x          $this->opening[$frame->bidi ? self::BIDI : self::UNI]->raise($frame->maximum);
    115             }
    116
+   117   299x      public function connectionData(int $bytes): void
    118             {
+   119   299x          if ($bytes > $this->receiveData->available()) {
+   120     2x              throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent stream data past the MAX_DATA %d we advertised; close the connection.', $this->receiveData->limit()));
    121                 }
    122
+   123   298x          $this->receiveData->consume($bytes);
    124             }
    125
    126             /**
    127              * @return list<MaxData|MaxStreamData|MaxStreams>
    128              */
+   129   428x      public function updates(): array
    130             {
+   131   428x          $frames = [];
+   132   428x          $consumed = $this->retired;
    133
+   134   428x          foreach ($this->receives as $stream) {
+   135   312x              $frame = $stream->update();
+   136   312x              if (null !== $frame) {
+   137    25x                  $frames[] = $frame;
    138                     }
+   139   312x              $consumed += $stream->consumed();
    140                 }
    141
+   142   428x          $maximum = $this->receiveData->advance($consumed, $this->local->initialMaxData);
+   143   428x          if (null !== $maximum) {
+   144    16x              $frames[] = new MaxData($maximum);
    145                 }
    146
+   147   428x          $this->release();
    148
+   149   428x          foreach ([self::BIDI => $this->local->initialMaxStreamsBidi, self::UNI => $this->local->initialMaxStreamsUni] as $type => $initial) {
+   150   428x              $maximum = $this->accepting[$type]->advance($this->closed[$type], $initial);
+   151   428x              if (null !== $maximum) {
+   152     4x                  $frames[] = new MaxStreams($maximum, self::BIDI === $type);
    153                     }
    154                 }
    155
+   156   428x          return $frames;
    157             }
    158
+   159   305x      public function known(int $id): bool
    160             {
+   161   305x          return $this->role->initiated($id) || $id >> 2 < $this->accepting[self::type($id)]->used();
    162             }
    163
+   164     5x      public function current(MaxData|MaxStreamData|MaxStreams $frame): MaxData|MaxStreamData|MaxStreams|null
    165             {
    166                 return match (true) {
+   167     5x              $frame instanceof MaxData => new MaxData($this->receiveData->limit()),
+   168     3x              $frame instanceof MaxStreams => new MaxStreams($this->accepting[$frame->bidi ? self::BIDI : self::UNI]->limit(), $frame->bidi),
+   169     5x              default => ($this->receives[$frame->streamId] ?? null)?->maximum(),
    170                 };
    171             }
    172
    173             /**
    174              * @return list<DataBlocked|StreamDataBlocked|StreamsBlocked>
    175              */
+   176   419x      public function blocked(): array
    177             {
+   178   419x          $frames = [];
    179
+   180   419x          $limit = $this->sendData->blocked();
+   181   419x          if (null !== $limit) {
+   182     4x              $frames[] = new DataBlocked($limit);
    183                 }
    184
+   185   419x          foreach ($this->sends as $stream) {
+   186   305x              $frame = $stream->blocked();
+   187   305x              if (null !== $frame) {
+   188    23x                  $frames[] = $frame;
    189                     }
    190                 }
    191
+   192   419x          foreach ([self::BIDI, self::UNI] as $type) {
+   193   419x              $limit = $this->opening[$type]->blocked();
+   194   419x              if (null !== $limit) {
+   195     5x                  $frames[] = new StreamsBlocked($limit, self::BIDI === $type);
    196                     }
    197                 }
    198
+   199   419x          return $frames;
    200             }
    201
+   202   323x      private function open(int $type): ?int
    203             {
+   204   323x          $credit = $this->opening[$type];
    205
+   206   323x          if (0 === $credit->want(1)) {
+   207     5x              return null;
    208                 }
    209
+   210   323x          $id = $credit->used() << 2 | $type << 1 | $this->role->value;
+   211   323x          $credit->consume(1);
+   212   323x          $this->create($id);
    213
+   214   323x          return $id;
    215             }
    216
+   217   305x      private function accept(int $id): void
    218             {
+   219   305x          $type = self::type($id);
+   220   305x          $credit = $this->accepting[$type];
    221
+   222   305x          if ($id >> 2 >= $credit->limit()) {
+   223     4x              throw new ProtocolError(TransportError::StreamLimitError, \sprintf('The peer opened stream %d, beyond the %d %s streams we allow; close the connection.', $id, $credit->limit(), self::BIDI === $type ? 'bidirectional' : 'unidirectional'));
    224                 }
    225
+   226   302x          for ($index = $credit->used(); $index <= $id >> 2; ++$index) {
+   227   302x              $opened = $index << 2 | $type << 1 | ($id & 1);
+   228   302x              $credit->consume(1);
+   229   302x              $this->create($opened);
+   230   302x              $this->incoming[] = $opened;
    231                 }
    232             }
    233
+   234   310x      private function opened(int $id): void
    235             {
+   236   310x          if ($id >> 2 >= $this->opening[self::type($id)]->used()) {
+   237     3x              throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent a frame for stream %d, which we have not opened; close the connection.', $id));
    238                 }
    239             }
    240
+   241   333x      private function create(int $id): void
    242             {
+   243   333x          $local = $this->role->initiated($id);
    244
+   245   333x          if (self::UNI === self::type($id)) {
+   246   286x              if ($local) {
+   247   262x                  $this->sends[$id] = new SendStream($id, $this->peer->initialMaxStreamDataUni, $this->sendData);
    248                     } else {
+   249   269x                  $this->receives[$id] = new ReceiveStream($id, $this->local->initialMaxStreamDataUni);
    250                     }
    251
+   252   286x              return;
    253                 }
    254
+   255   301x          $this->sends[$id] = new SendStream($id, $local ? $this->peer->initialMaxStreamDataBidiRemote : $this->peer->initialMaxStreamDataBidiLocal, $this->sendData);
+   256   301x          $this->receives[$id] = new ReceiveStream($id, $local ? $this->local->initialMaxStreamDataBidiLocal : $this->local->initialMaxStreamDataBidiRemote);
    257             }
    258
+   259   428x      private function release(): void
    260             {
+   261   428x          foreach (array_keys($this->sends + $this->receives) as $id) {
+   262   316x              $send = $this->sends[$id] ?? null;
+   263   316x              $receive = $this->receives[$id] ?? null;
    264
+   265   316x              if (($send !== null && !$send->done()) || ($receive !== null && !$receive->done())) {
+   266   315x                  continue;
    267                     }
    268
+   269   234x              $this->retired += $receive?->consumed() ?? 0;
+   270   234x              unset($this->sends[$id], $this->receives[$id]);
    271
+   272   234x              if (!$this->role->initiated($id)) {
+   273    29x                  ++$this->closed[self::type($id)];
    274                     }
    275                 }
    276             }
    277
    278             /**
    279              * @return 0|1
    280              */
+   281   338x      private static function type(int $id): int
    282             {
+   283   338x          return $id >> 1 & 1;
    284             }
    285         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
