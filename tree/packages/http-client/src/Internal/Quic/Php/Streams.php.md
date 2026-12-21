[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Streams.php`

# `packages/http-client/src/Internal/Quic/Php/Streams.php`

**100.0%** of lines covered: 95 of 95.

[View on GitHub](https://github.com/psr-components/psr-components/blob/999cced9e4574403523e93006c90cf758bb79ce6/packages/http-client/src/Internal/Quic/Php/Streams.php) at `999cced`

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
+    47   181x      public function __construct(private readonly Role $role, private readonly TransportParameters $local, private readonly TransportParameters $peer)
     48             {
+    49   181x          $this->sendData = new FlowCredit($peer->initialMaxData);
+    50   181x          $this->receiveData = new FlowCredit($local->initialMaxData);
+    51   181x          $this->opening = [new FlowCredit($peer->initialMaxStreamsBidi), new FlowCredit($peer->initialMaxStreamsUni)];
+    52   181x          $this->accepting = [new FlowCredit($local->initialMaxStreamsBidi), new FlowCredit($local->initialMaxStreamsUni)];
     53             }
     54
+    55    59x      public function openBidirectional(): ?int
     56             {
+    57    59x          return $this->open(self::BIDI);
     58             }
     59
+    60    33x      public function openUnidirectional(): ?int
     61             {
+    62    33x          return $this->open(self::UNI);
     63             }
     64
+    65    68x      public function send(int $id): ?SendStream
     66             {
+    67    68x          if ($this->role->initiated($id)) {
+    68    63x              $this->opened($id);
+    69    31x          } elseif (self::UNI === self::type($id)) {
+    70     1x              throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent MAX_STREAM_DATA or STOP_SENDING for stream %d, which only the peer sends on; close the connection.', $id));
     71                 } else {
+    72    30x              $this->accept($id);
     73                 }
     74
+    75    64x          return $this->sends[$id] ?? null;
     76             }
     77
+    78    69x      public function receive(int $id): ?ReceiveStream
     79             {
+    80    69x          if (!$this->role->initiated($id)) {
+    81    63x              $this->accept($id);
+    82    34x          } elseif (self::UNI === self::type($id)) {
+    83     3x              throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent STREAM, RESET_STREAM or STREAM_DATA_BLOCKED for stream %d, which only we send on; close the connection.', $id));
     84                 } else {
+    85    31x              $this->opened($id);
     86                 }
     87
+    88    63x          return $this->receives[$id] ?? null;
     89             }
     90
     91             /**
     92              * @return list<int>
     93              */
+    94   150x      public function incoming(): array
     95             {
+    96   150x          $incoming = $this->incoming;
+    97   150x          $this->incoming = [];
     98
+    99   150x          return $incoming;
    100             }
    101
+   102    15x      public function maxData(MaxData $frame): void
    103             {
+   104    15x          $this->sendData->raise($frame->maximum);
    105             }
    106
+   107     3x      public function maxStreams(MaxStreams $frame): void
    108             {
+   109     3x          $this->opening[$frame->bidi ? self::BIDI : self::UNI]->raise($frame->maximum);
    110             }
    111
+   112    58x      public function connectionData(int $bytes): void
    113             {
+   114    58x          if ($bytes > $this->receiveData->available()) {
+   115     2x              throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent stream data past the MAX_DATA %d we advertised; close the connection.', $this->receiveData->limit()));
    116                 }
    117
+   118    57x          $this->receiveData->consume($bytes);
    119             }
    120
    121             /**
    122              * @return list<MaxData|MaxStreamData|MaxStreams>
    123              */
+   124   161x      public function updates(): array
    125             {
+   126   161x          $frames = [];
+   127   161x          $consumed = $this->retired;
    128
+   129   161x          foreach ($this->receives as $stream) {
+   130    69x              $frame = $stream->update();
+   131    69x              if (null !== $frame) {
+   132    24x                  $frames[] = $frame;
    133                     }
+   134    69x              $consumed += $stream->consumed();
    135                 }
    136
+   137   161x          $maximum = $this->receiveData->advance($consumed, $this->local->initialMaxData);
+   138   161x          if (null !== $maximum) {
+   139    16x              $frames[] = new MaxData($maximum);
    140                 }
    141
+   142   161x          $this->release();
    143
+   144   161x          foreach ([self::BIDI => $this->local->initialMaxStreamsBidi, self::UNI => $this->local->initialMaxStreamsUni] as $type => $initial) {
+   145   161x              $maximum = $this->accepting[$type]->advance($this->closed[$type], $initial);
+   146   161x              if (null !== $maximum) {
+   147     4x                  $frames[] = new MaxStreams($maximum, self::BIDI === $type);
    148                     }
    149                 }
    150
+   151   161x          return $frames;
    152             }
    153
+   154    62x      public function known(int $id): bool
    155             {
+   156    62x          return $this->role->initiated($id) || $id >> 2 < $this->accepting[self::type($id)]->used();
    157             }
    158
+   159     5x      public function current(MaxData|MaxStreamData|MaxStreams $frame): MaxData|MaxStreamData|MaxStreams|null
    160             {
    161                 return match (true) {
+   162     5x              $frame instanceof MaxData => new MaxData($this->receiveData->limit()),
+   163     3x              $frame instanceof MaxStreams => new MaxStreams($this->accepting[$frame->bidi ? self::BIDI : self::UNI]->limit(), $frame->bidi),
+   164     5x              default => ($this->receives[$frame->streamId] ?? null)?->maximum(),
    165                 };
    166             }
    167
    168             /**
    169              * @return list<DataBlocked|StreamDataBlocked|StreamsBlocked>
    170              */
+   171   152x      public function blocked(): array
    172             {
+   173   152x          $frames = [];
    174
+   175   152x          $limit = $this->sendData->blocked();
+   176   152x          if (null !== $limit) {
+   177     4x              $frames[] = new DataBlocked($limit);
    178                 }
    179
+   180   152x          foreach ($this->sends as $stream) {
+   181    61x              $frame = $stream->blocked();
+   182    61x              if (null !== $frame) {
+   183    13x                  $frames[] = $frame;
    184                     }
    185                 }
    186
+   187   152x          foreach ([self::BIDI, self::UNI] as $type) {
+   188   152x              $limit = $this->opening[$type]->blocked();
+   189   152x              if (null !== $limit) {
+   190     4x                  $frames[] = new StreamsBlocked($limit, self::BIDI === $type);
    191                     }
    192                 }
    193
+   194   152x          return $frames;
    195             }
    196
+   197    79x      private function open(int $type): ?int
    198             {
+   199    79x          $credit = $this->opening[$type];
    200
+   201    79x          if (0 === $credit->want(1)) {
+   202     4x              return null;
    203                 }
    204
+   205    79x          $id = $credit->used() << 2 | $type << 1 | $this->role->value;
+   206    79x          $credit->consume(1);
+   207    79x          $this->create($id);
    208
+   209    79x          return $id;
    210             }
    211
+   212    64x      private function accept(int $id): void
    213             {
+   214    64x          $type = self::type($id);
+   215    64x          $credit = $this->accepting[$type];
    216
+   217    64x          if ($id >> 2 >= $credit->limit()) {
+   218     4x              throw new ProtocolError(TransportError::StreamLimitError, \sprintf('The peer opened stream %d, beyond the %d %s streams we allow; close the connection.', $id, $credit->limit(), self::BIDI === $type ? 'bidirectional' : 'unidirectional'));
    219                 }
    220
+   221    61x          for ($index = $credit->used(); $index <= $id >> 2; ++$index) {
+   222    61x              $opened = $index << 2 | $type << 1 | ($id & 1);
+   223    61x              $credit->consume(1);
+   224    61x              $this->create($opened);
+   225    61x              $this->incoming[] = $opened;
    226                 }
    227             }
    228
+   229    67x      private function opened(int $id): void
    230             {
+   231    67x          if ($id >> 2 >= $this->opening[self::type($id)]->used()) {
+   232     3x              throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent a frame for stream %d, which we have not opened; close the connection.', $id));
    233                 }
    234             }
    235
+   236    89x      private function create(int $id): void
    237             {
+   238    89x          $local = $this->role->initiated($id);
    239
+   240    89x          if (self::UNI === self::type($id)) {
+   241    43x              if ($local) {
+   242    33x                  $this->sends[$id] = new SendStream($id, $this->peer->initialMaxStreamDataUni, $this->sendData);
    243                     } else {
+   244    28x                  $this->receives[$id] = new ReceiveStream($id, $this->local->initialMaxStreamDataUni);
    245                     }
    246
+   247    43x              return;
    248                 }
    249
+   250    60x          $this->sends[$id] = new SendStream($id, $local ? $this->peer->initialMaxStreamDataBidiRemote : $this->peer->initialMaxStreamDataBidiLocal, $this->sendData);
+   251    60x          $this->receives[$id] = new ReceiveStream($id, $local ? $this->local->initialMaxStreamDataBidiLocal : $this->local->initialMaxStreamDataBidiRemote);
    252             }
    253
+   254   161x      private function release(): void
    255             {
+   256   161x          foreach (array_keys($this->sends + $this->receives) as $id) {
+   257    72x              $send = $this->sends[$id] ?? null;
+   258    72x              $receive = $this->receives[$id] ?? null;
    259
+   260    72x              if (($send !== null && !$send->done()) || ($receive !== null && !$receive->done())) {
+   261    71x                  continue;
    262                     }
    263
+   264    37x              $this->retired += $receive?->consumed() ?? 0;
+   265    37x              unset($this->sends[$id], $this->receives[$id]);
    266
+   267    37x              if (!$this->role->initiated($id)) {
+   268    23x                  ++$this->closed[self::type($id)];
    269                     }
    270                 }
    271             }
    272
    273             /**
    274              * @return 0|1
    275              */
+   276    94x      private static function type(int $id): int
    277             {
+   278    94x          return $id >> 1 & 1;
    279             }
    280         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
