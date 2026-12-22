[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Streams.php`

# `packages/http-client/src/Internal/Quic/Php/Streams.php`

**100.0%** of lines covered: 96 of 96.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/http-client/src/Internal/Quic/Php/Streams.php) at `ec97527`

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
+    47   430x      public function __construct(private readonly Role $role, private readonly TransportParameters $local, private readonly TransportParameters $peer)
     48             {
+    49   430x          $this->sendData = new FlowCredit($peer->initialMaxData);
+    50   430x          $this->receiveData = new FlowCredit($local->initialMaxData);
+    51   430x          $this->opening = [new FlowCredit($peer->initialMaxStreamsBidi), new FlowCredit($peer->initialMaxStreamsUni)];
+    52   430x          $this->accepting = [new FlowCredit($local->initialMaxStreamsBidi), new FlowCredit($local->initialMaxStreamsUni)];
     53             }
     54
+    55   287x      public function openBidirectional(): ?int
     56             {
+    57   287x          return $this->open(self::BIDI);
     58             }
     59
+    60   218x      public function availableBidirectional(): int
     61             {
+    62   218x          return $this->opening[self::BIDI]->available();
     63             }
     64
+    65   249x      public function openUnidirectional(): ?int
     66             {
+    67   249x          return $this->open(self::UNI);
     68             }
     69
+    70   298x      public function send(int $id): ?SendStream
     71             {
+    72   298x          if ($this->role->initiated($id)) {
+    73   293x              $this->opened($id);
+    74    31x          } elseif (self::UNI === self::type($id)) {
+    75     1x              throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent MAX_STREAM_DATA or STOP_SENDING for stream %d, which only the peer sends on; close the connection.', $id));
     76                 } else {
+    77    30x              $this->accept($id);
     78                 }
     79
+    80   294x          return $this->sends[$id] ?? null;
     81             }
     82
+    83   298x      public function receive(int $id): ?ReceiveStream
     84             {
+    85   298x          if (!$this->role->initiated($id)) {
+    86   292x              $this->accept($id);
+    87   260x          } elseif (self::UNI === self::type($id)) {
+    88     3x              throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent STREAM, RESET_STREAM or STREAM_DATA_BLOCKED for stream %d, which only we send on; close the connection.', $id));
     89                 } else {
+    90   257x              $this->opened($id);
     91                 }
     92
+    93   292x          return $this->receives[$id] ?? null;
     94             }
     95
     96             /**
     97              * @return list<int>
     98              */
+    99   375x      public function incoming(): array
    100             {
+   101   375x          $incoming = $this->incoming;
+   102   375x          $this->incoming = [];
    103
+   104   375x          return $incoming;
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
+   117   287x      public function connectionData(int $bytes): void
    118             {
+   119   287x          if ($bytes > $this->receiveData->available()) {
+   120     2x              throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent stream data past the MAX_DATA %d we advertised; close the connection.', $this->receiveData->limit()));
    121                 }
    122
+   123   286x          $this->receiveData->consume($bytes);
    124             }
    125
    126             /**
    127              * @return list<MaxData|MaxStreamData|MaxStreams>
    128              */
+   129   402x      public function updates(): array
    130             {
+   131   402x          $frames = [];
+   132   402x          $consumed = $this->retired;
    133
+   134   402x          foreach ($this->receives as $stream) {
+   135   299x              $frame = $stream->update();
+   136   299x              if (null !== $frame) {
+   137    25x                  $frames[] = $frame;
    138                     }
+   139   299x              $consumed += $stream->consumed();
    140                 }
    141
+   142   402x          $maximum = $this->receiveData->advance($consumed, $this->local->initialMaxData);
+   143   402x          if (null !== $maximum) {
+   144    16x              $frames[] = new MaxData($maximum);
    145                 }
    146
+   147   402x          $this->release();
    148
+   149   402x          foreach ([self::BIDI => $this->local->initialMaxStreamsBidi, self::UNI => $this->local->initialMaxStreamsUni] as $type => $initial) {
+   150   402x              $maximum = $this->accepting[$type]->advance($this->closed[$type], $initial);
+   151   402x              if (null !== $maximum) {
+   152     4x                  $frames[] = new MaxStreams($maximum, self::BIDI === $type);
    153                     }
    154                 }
    155
+   156   402x          return $frames;
    157             }
    158
+   159   292x      public function known(int $id): bool
    160             {
+   161   292x          return $this->role->initiated($id) || $id >> 2 < $this->accepting[self::type($id)]->used();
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
+   176   393x      public function blocked(): array
    177             {
+   178   393x          $frames = [];
    179
+   180   393x          $limit = $this->sendData->blocked();
+   181   393x          if (null !== $limit) {
+   182     4x              $frames[] = new DataBlocked($limit);
    183                 }
    184
+   185   393x          foreach ($this->sends as $stream) {
+   186   292x              $frame = $stream->blocked();
+   187   292x              if (null !== $frame) {
+   188    23x                  $frames[] = $frame;
    189                     }
    190                 }
    191
+   192   393x          foreach ([self::BIDI, self::UNI] as $type) {
+   193   393x              $limit = $this->opening[$type]->blocked();
+   194   393x              if (null !== $limit) {
+   195     5x                  $frames[] = new StreamsBlocked($limit, self::BIDI === $type);
    196                     }
    197                 }
    198
+   199   393x          return $frames;
    200             }
    201
+   202   310x      private function open(int $type): ?int
    203             {
+   204   310x          $credit = $this->opening[$type];
    205
+   206   310x          if (0 === $credit->want(1)) {
+   207     5x              return null;
    208                 }
    209
+   210   310x          $id = $credit->used() << 2 | $type << 1 | $this->role->value;
+   211   310x          $credit->consume(1);
+   212   310x          $this->create($id);
    213
+   214   310x          return $id;
    215             }
    216
+   217   293x      private function accept(int $id): void
    218             {
+   219   293x          $type = self::type($id);
+   220   293x          $credit = $this->accepting[$type];
    221
+   222   293x          if ($id >> 2 >= $credit->limit()) {
+   223     4x              throw new ProtocolError(TransportError::StreamLimitError, \sprintf('The peer opened stream %d, beyond the %d %s streams we allow; close the connection.', $id, $credit->limit(), self::BIDI === $type ? 'bidirectional' : 'unidirectional'));
    224                 }
    225
+   226   290x          for ($index = $credit->used(); $index <= $id >> 2; ++$index) {
+   227   290x              $opened = $index << 2 | $type << 1 | ($id & 1);
+   228   290x              $credit->consume(1);
+   229   290x              $this->create($opened);
+   230   290x              $this->incoming[] = $opened;
    231                 }
    232             }
    233
+   234   297x      private function opened(int $id): void
    235             {
+   236   297x          if ($id >> 2 >= $this->opening[self::type($id)]->used()) {
+   237     3x              throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent a frame for stream %d, which we have not opened; close the connection.', $id));
    238                 }
    239             }
    240
+   241   320x      private function create(int $id): void
    242             {
+   243   320x          $local = $this->role->initiated($id);
    244
+   245   320x          if (self::UNI === self::type($id)) {
+   246   273x              if ($local) {
+   247   249x                  $this->sends[$id] = new SendStream($id, $this->peer->initialMaxStreamDataUni, $this->sendData);
    248                     } else {
+   249   257x                  $this->receives[$id] = new ReceiveStream($id, $this->local->initialMaxStreamDataUni);
    250                     }
    251
+   252   273x              return;
    253                 }
    254
+   255   288x          $this->sends[$id] = new SendStream($id, $local ? $this->peer->initialMaxStreamDataBidiRemote : $this->peer->initialMaxStreamDataBidiLocal, $this->sendData);
+   256   288x          $this->receives[$id] = new ReceiveStream($id, $local ? $this->local->initialMaxStreamDataBidiLocal : $this->local->initialMaxStreamDataBidiRemote);
    257             }
    258
+   259   402x      private function release(): void
    260             {
+   261   402x          foreach (array_keys($this->sends + $this->receives) as $id) {
+   262   303x              $send = $this->sends[$id] ?? null;
+   263   303x              $receive = $this->receives[$id] ?? null;
    264
+   265   303x              if (($send !== null && !$send->done()) || ($receive !== null && !$receive->done())) {
+   266   302x                  continue;
    267                     }
    268
+   269   225x              $this->retired += $receive?->consumed() ?? 0;
+   270   225x              unset($this->sends[$id], $this->receives[$id]);
    271
+   272   225x              if (!$this->role->initiated($id)) {
+   273    29x                  ++$this->closed[self::type($id)];
    274                     }
    275                 }
    276             }
    277
    278             /**
    279              * @return 0|1
    280              */
+   281   325x      private static function type(int $id): int
    282             {
+   283   325x          return $id >> 1 & 1;
    284             }
    285         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
