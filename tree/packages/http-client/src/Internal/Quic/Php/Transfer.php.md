[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Transfer.php`

# `packages/http-client/src/Internal/Quic/Php/Transfer.php`

**100.0%** of lines covered: 100 of 100.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ad541fd30f54a801e51c1966934db1bb2ecaf492/packages/http-client/src/Internal/Quic/Php/Transfer.php) at `ad541fd`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-25 | no change | 100.0% | [#81 fix\(http-client\): hold at most 1 MiB of unacknowledged request data per HTTP/3 connection](https://github.com/psr-components/psr-components/pull/81) |
| 2026-12-23 | no change | 100.0% | [#62 fix\(http-client\): tighten QUIC stream resets, probes and ACKs, and the TLS suite list](https://github.com/psr-components/psr-components/pull/62) |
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
      7         use LogicException;
      8         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
      9         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxData;
     10         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
     11         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreams;
     12         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\NewConnectionId;
     13         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathChallenge;
     14         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathResponse;
     15         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
     16         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
     17         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
     18         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
     19         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamDataBlocked;
     20
     21         /**
     22          * @internal
     23          */
     24         final class Transfer
     25         {
     26             public const int SEND_BUFFER = 1_048_576;
     27
     28             private Streams $streams;
     29
     30             private int $held = 0;
     31
     32             /** @var array<int, true> */
     33             private array $active = [];
     34
     35             /** @var array<int, int> */
     36             private array $stops = [];
     37
+    38   605x      public function __construct(private readonly TransportParameters $local, private readonly PacketSpace $space, private readonly ConnectionIds $cids)
     39             {
+    40   605x          $this->streams = new Streams(Role::Client, $local, new TransportParameters());
     41             }
     42
+    43   528x      public function establish(TransportParameters $peer): void
     44             {
+    45   528x          $this->streams = new Streams(Role::Client, $this->local, $peer);
     46             }
     47
+    48   393x      public function openBidirectional(): ?int
     49             {
+    50   393x          return $this->opened($this->streams->openBidirectional());
     51             }
     52
+    53   274x      public function availableBidirectional(): int
     54             {
+    55   274x          return $this->streams->availableBidirectional();
     56             }
     57
+    58   276x      public function openUnidirectional(): ?int
     59             {
+    60   276x          return $this->opened($this->streams->openUnidirectional());
     61             }
     62
+    63   390x      public function write(int $id, string $bytes, bool $fin): int
     64             {
+    65   390x          $stream = $this->sending($id);
+    66   388x          $written = 0;
     67
+    68   388x          if ($stream instanceof SendStream) {
+    69   388x              $room = self::SEND_BUFFER - $this->held;
+    70   388x              $whole = \strlen($bytes) <= $room;
+    71   388x              $written = $stream->write($whole ? $bytes : substr($bytes, 0, $room), $fin && $whole);
+    72   388x              $this->held += $written;
     73                 }
     74
+    75   388x          $this->active[$id] = true;
+    76   388x          $this->flow();
     77
+    78   388x          return $written;
     79             }
     80
+    81    24x      public function writable(int $id): int
     82             {
+    83    24x          return min($this->sending($id)?->writable() ?? 0, self::SEND_BUFFER - $this->held);
     84             }
     85
+    86   370x      public function read(int $id): string
     87             {
+    88   370x          $bytes = $this->receiving($id)?->read() ?? '';
+    89   368x          $this->flow();
     90
+    91   368x          return $bytes;
     92             }
     93
+    94   363x      public function finished(int $id): bool
     95             {
+    96   363x          return $this->streams->known($id) && ($this->receiving($id)?->finished() ?? true);
     97             }
     98
     99             /**
    100              * @return list<int>
    101              */
+   102   286x      public function incoming(): array
    103             {
+   104   286x          return $this->streams->incoming();
    105             }
    106
+   107   298x      public function resetReceived(int $id): ?int
    108             {
+   109   298x          return $this->receiving($id)?->resetCode();
    110             }
    111
+   112   276x      public function stopReceived(int $id): ?int
    113             {
+   114   276x          return $this->stops[$id] ?? null;
    115             }
    116
+   117    57x      public function reset(int $id, int $code): void
    118             {
+   119    57x          $stream = $this->sending($id);
    120
+   121    57x          if ($stream instanceof SendStream) {
+   122    46x              $held = $stream->unacknowledged();
+   123    46x              $this->queue($stream->reset($code));
+   124    46x              $this->held -= $held - $stream->unacknowledged();
    125                 }
    126
+   127    57x          $this->flow();
    128             }
    129
+   130    60x      public function stop(int $id, int $code): void
    131             {
+   132    60x          $this->queue($this->receiving($id)?->stop($code));
+   133    60x          $this->flow();
    134             }
    135
+   136   409x      public function frame(object $frame): void
    137             {
+   138   409x          if ($frame instanceof Stream) {
+   139   381x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->data($frame) ?? 0);
+   140   127x          } elseif ($frame instanceof ResetStream) {
+   141    61x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->reset($frame) ?? 0);
+   142    81x          } elseif ($frame instanceof StopSending) {
+   143    22x              $stream = $this->streams->send($frame->streamId);
    144
+   145    22x              if ($stream instanceof SendStream) {
+   146    22x                  $this->stops[$frame->streamId] ??= $frame->errorCode;
+   147    22x                  $held = $stream->unacknowledged();
+   148    22x                  $this->queue($stream->stopped($frame->errorCode));
+   149    22x                  $this->held -= $held - $stream->unacknowledged();
    150                     }
+   151    63x          } elseif ($frame instanceof MaxData) {
+   152    14x              $this->streams->maxData($frame);
+   153    62x          } elseif ($frame instanceof MaxStreamData) {
+   154    18x              $this->streams->send($frame->streamId)?->credit($frame->maximum);
+   155    48x          } elseif ($frame instanceof MaxStreams) {
+   156    14x              $this->streams->maxStreams($frame);
+   157    43x          } elseif ($frame instanceof StreamDataBlocked) {
+   158     8x              $this->streams->receive($frame->streamId);
+   159    39x          } elseif ($frame instanceof NewConnectionId) {
+   160     6x              $this->queue(...$this->cids->add($frame));
+   161    36x          } elseif ($frame instanceof PathChallenge) {
+   162     6x              $this->queue(new PathResponse($frame->data));
    163                 }
    164             }
    165
+   166   372x      public function acked(object $frame): void
    167             {
+   168   372x          if ($frame instanceof Stream) {
+   169   352x              $stream = $this->streams->send($frame->streamId);
    170
+   171   352x              if ($stream instanceof SendStream) {
+   172   352x                  $held = $stream->unacknowledged();
+   173   352x                  $stream->acked($frame->offset, \strlen($frame->data), $frame->fin);
+   174   352x                  $this->held -= $held - $stream->unacknowledged();
    175                     }
+   176    91x          } elseif ($frame instanceof ResetStream) {
+   177    22x              $this->streams->send($frame->streamId)?->resetAcknowledged();
+   178    84x          } elseif ($frame instanceof RetireConnectionId) {
+   179     3x              $this->cids->retirementAcked($frame->sequence);
    180                 }
    181             }
    182
+   183    62x      public function lost(object $frame): void
    184             {
+   185    62x          if ($frame instanceof Stream) {
+   186    32x              $this->streams->send($frame->streamId)?->lost($frame->offset, \strlen($frame->data), $frame->fin);
+   187    32x              $this->active = [$frame->streamId => true] + $this->active;
+   188    48x          } elseif ($frame instanceof MaxData || $frame instanceof MaxStreamData || $frame instanceof MaxStreams) {
+   189     6x              $this->queue($this->streams->current($frame));
+   190    43x          } elseif ($frame instanceof ResetStream) {
+   191     4x              $this->queue($this->streams->send($frame->streamId)?->lostReset());
+   192    39x          } elseif ($frame instanceof StopSending) {
+   193     9x              $this->queue($this->streams->receive($frame->streamId)?->lostStop());
+   194    31x          } elseif (!$frame instanceof Ack && !$frame instanceof PathResponse) {
+   195     5x              $this->queue($frame);
    196                 }
    197             }
    198
+   199   512x      public function nextStream(int $room): ?Stream
    200             {
+   201   512x          foreach (array_keys($this->active) as $id) {
+   202   374x              unset($this->active[$id]);
+   203   374x              $frame = $this->streams->send($id)?->next($room);
    204
+   205   374x              if ($frame instanceof Stream) {
+   206   373x                  $this->active[$id] = true;
    207
+   208   373x                  return $frame;
    209                     }
    210                 }
    211
+   212   512x          return null;
    213             }
    214
+   215   547x      public function flow(): void
    216             {
+   217   547x          foreach ([...$this->streams->updates(), ...$this->streams->blocked()] as $frame) {
+   218    59x              $this->queue($frame);
    219                 }
    220
+   221   547x          $this->forgetStops();
    222             }
    223
+   224   547x      private function forgetStops(): void
    225             {
+   226   547x          foreach (array_keys($this->stops) as $id) {
+   227    22x              if (!$this->streams->holds($id)) {
+   228    11x                  unset($this->stops[$id]);
    229                     }
    230                 }
    231             }
    232
+   233   390x      private function sending(int $id): ?SendStream
    234             {
    235                 try {
+   236   390x              if ($this->streams->known($id)) {
+   237   390x                  return $this->streams->send($id);
    238                     }
+   239     1x          } catch (ProtocolError) {
    240                 }
    241
+   242     3x          throw new LogicException(\sprintf('Stream %d is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.', $id));
    243             }
    244
+   245   384x      private function receiving(int $id): ?ReceiveStream
    246             {
    247                 try {
+   248   384x              return $this->streams->known($id) ? $this->streams->receive($id) : null;
+   249     2x          } catch (ProtocolError) {
+   250     2x              throw new LogicException(\sprintf('Stream %d is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.', $id));
    251                 }
    252             }
    253
+   254   400x      private function opened(?int $id): ?int
    255             {
+   256   400x          $this->flow();
    257
+   258   400x          return $id;
    259             }
    260
+   261   136x      private function queue(?object ...$frames): void
    262             {
+   263   136x          foreach ($frames as $frame) {
+   264   136x              if ($frame !== null) {
+   265   127x                  $this->space->queue($frame);
    266                     }
    267                 }
    268             }
    269         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
