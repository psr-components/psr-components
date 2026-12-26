[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Transfer.php`

# `packages/http-client/src/Internal/Quic/Php/Transfer.php`

**100.0%** of lines covered: 103 of 103.

[View on GitHub](https://github.com/psr-components/psr-components/blob/bffd0d35987cbdc057bfc1f38c8ffa148a41ad88/packages/http-client/src/Internal/Quic/Php/Transfer.php) at `bffd0d3`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-26 | no change | 100.0% | [#96 fix\(http-client\): resend a lost STOP\_SENDING and report factory and body sink failures precisely](https://github.com/psr-components/psr-components/pull/96) |
| 2026-12-25 | no change | 100.0% | [#92 fix\(http-client\): fair HTTP/3 uploads, resets that prove a response began, ASCII-only certificate names](https://github.com/psr-components/psr-components/pull/92) |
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
+    38   623x      public function __construct(private readonly TransportParameters $local, private readonly PacketSpace $space, private readonly ConnectionIds $cids)
     39             {
+    40   623x          $this->streams = new Streams(Role::Client, $local, new TransportParameters());
     41             }
     42
+    43   545x      public function establish(TransportParameters $peer): void
     44             {
+    45   545x          $this->streams = new Streams(Role::Client, $this->local, $peer);
     46             }
     47
+    48   409x      public function openBidirectional(): ?int
     49             {
+    50   409x          return $this->opened($this->streams->openBidirectional());
     51             }
     52
+    53   285x      public function availableBidirectional(): int
     54             {
+    55   285x          return $this->streams->availableBidirectional();
     56             }
     57
+    58   287x      public function openUnidirectional(): ?int
     59             {
+    60   287x          return $this->opened($this->streams->openUnidirectional());
     61             }
     62
+    63   406x      public function write(int $id, string $bytes, bool $fin): int
     64             {
+    65   406x          $stream = $this->sending($id);
+    66   404x          $written = 0;
     67
+    68   404x          if ($stream instanceof SendStream) {
+    69   404x              $room = self::SEND_BUFFER - $this->held;
+    70   404x              $whole = \strlen($bytes) <= $room;
+    71   404x              $written = $stream->write($whole ? $bytes : substr($bytes, 0, $room), $fin && $whole);
+    72   404x              $this->held += $written;
     73                 }
     74
+    75   404x          $this->active[$id] = true;
+    76   404x          $this->flow();
     77
+    78   404x          return $written;
     79             }
     80
+    81    25x      public function writable(int $id): int
     82             {
+    83    25x          return min($this->sending($id)?->writable() ?? 0, self::SEND_BUFFER - $this->held);
     84             }
     85
+    86   381x      public function read(int $id): string
     87             {
+    88   381x          $bytes = $this->receiving($id)?->read() ?? '';
+    89   379x          $this->flow();
     90
+    91   379x          return $bytes;
     92             }
     93
+    94   374x      public function finished(int $id): bool
     95             {
+    96   374x          return $this->streams->known($id) && ($this->receiving($id)?->finished() ?? true);
     97             }
     98
     99             /**
    100              * @return list<int>
    101              */
+   102   297x      public function incoming(): array
    103             {
+   104   297x          return $this->streams->incoming();
    105             }
    106
+   107   310x      public function resetReceived(int $id): ?int
    108             {
+   109   310x          return $this->receiving($id)?->resetCode();
    110             }
    111
+   112    21x      public function resetFinalSize(int $id): ?int
    113             {
+   114    21x          return $this->receiving($id)?->resetFinalSize();
    115             }
    116
+   117   287x      public function stopReceived(int $id): ?int
    118             {
+   119   287x          return $this->stops[$id] ?? null;
    120             }
    121
+   122    58x      public function reset(int $id, int $code): void
    123             {
+   124    58x          $stream = $this->sending($id);
    125
+   126    58x          if ($stream instanceof SendStream) {
+   127    46x              $held = $stream->unacknowledged();
+   128    46x              $this->queue($stream->reset($code));
+   129    46x              $this->held -= $held - $stream->unacknowledged();
    130                 }
    131
+   132    58x          $this->flow();
    133             }
    134
+   135    64x      public function stop(int $id, int $code): void
    136             {
+   137    64x          $this->queue($this->receiving($id)?->stop($code));
+   138    64x          $this->flow();
    139             }
    140
+   141   424x      public function frame(object $frame): void
    142             {
+   143   424x          if ($frame instanceof Stream) {
+   144   395x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->data($frame) ?? 0);
+   145   134x          } elseif ($frame instanceof ResetStream) {
+   146    67x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->reset($frame) ?? 0);
+   147    82x          } elseif ($frame instanceof StopSending) {
+   148    22x              $stream = $this->streams->send($frame->streamId);
    149
+   150    22x              if ($stream instanceof SendStream) {
+   151    22x                  $this->stops[$frame->streamId] ??= $frame->errorCode;
+   152    22x                  $held = $stream->unacknowledged();
+   153    22x                  $this->queue($stream->stopped($frame->errorCode));
+   154    22x                  $this->held -= $held - $stream->unacknowledged();
    155                     }
+   156    64x          } elseif ($frame instanceof MaxData) {
+   157    14x              $this->streams->maxData($frame);
+   158    63x          } elseif ($frame instanceof MaxStreamData) {
+   159    18x              $this->streams->send($frame->streamId)?->credit($frame->maximum);
+   160    49x          } elseif ($frame instanceof MaxStreams) {
+   161    14x              $this->streams->maxStreams($frame);
+   162    43x          } elseif ($frame instanceof StreamDataBlocked) {
+   163     8x              $this->streams->receive($frame->streamId);
+   164    39x          } elseif ($frame instanceof NewConnectionId) {
+   165     6x              $this->queue(...$this->cids->add($frame));
+   166    36x          } elseif ($frame instanceof PathChallenge) {
+   167     6x              $this->queue(new PathResponse($frame->data));
    168                 }
    169             }
    170
+   171   386x      public function acked(object $frame): void
    172             {
+   173   386x          if ($frame instanceof Stream) {
+   174   364x              $stream = $this->streams->send($frame->streamId);
    175
+   176   364x              if ($stream instanceof SendStream) {
+   177   364x                  $held = $stream->unacknowledged();
+   178   364x                  $stream->acked($frame->offset, \strlen($frame->data), $frame->fin);
+   179   364x                  $this->held -= $held - $stream->unacknowledged();
    180                     }
+   181    94x          } elseif ($frame instanceof ResetStream) {
+   182    22x              $this->streams->send($frame->streamId)?->resetAcknowledged();
+   183    87x          } elseif ($frame instanceof StopSending) {
+   184    36x              $this->streams->receive($frame->streamId)?->stopAcknowledged();
+   185    56x          } elseif ($frame instanceof RetireConnectionId) {
+   186     3x              $this->cids->retirementAcked($frame->sequence);
    187                 }
    188             }
    189
+   190    65x      public function lost(object $frame): void
    191             {
+   192    65x          if ($frame instanceof Stream) {
+   193    34x              $this->streams->send($frame->streamId)?->lost($frame->offset, \strlen($frame->data), $frame->fin);
+   194    34x              $this->active = [$frame->streamId => true] + $this->active;
+   195    51x          } elseif ($frame instanceof MaxData || $frame instanceof MaxStreamData || $frame instanceof MaxStreams) {
+   196     7x              $this->queue($this->streams->current($frame));
+   197    46x          } elseif ($frame instanceof ResetStream) {
+   198     4x              $this->queue($this->streams->send($frame->streamId)?->lostReset());
+   199    42x          } elseif ($frame instanceof StopSending) {
+   200    12x              $this->queue($this->streams->receive($frame->streamId)?->lostStop());
+   201    31x          } elseif (!$frame instanceof Ack && !$frame instanceof PathResponse) {
+   202     5x              $this->queue($frame);
    203                 }
    204             }
    205
+   206   526x      public function nextStream(int $room): ?Stream
    207             {
+   208   526x          foreach (array_keys($this->active) as $id) {
+   209   387x              unset($this->active[$id]);
+   210   387x              $frame = $this->streams->send($id)?->next($room);
    211
+   212   387x              if ($frame instanceof Stream) {
+   213   386x                  $this->active[$id] = true;
    214
+   215   386x                  return $frame;
    216                     }
    217                 }
    218
+   219   526x          return null;
    220             }
    221
+   222   565x      public function flow(): void
    223             {
+   224   565x          foreach ([...$this->streams->updates(), ...$this->streams->blocked()] as $frame) {
+   225    58x              $this->queue($frame);
    226                 }
    227
+   228   565x          $this->forgetStops();
    229             }
    230
+   231   565x      private function forgetStops(): void
    232             {
+   233   565x          foreach (array_keys($this->stops) as $id) {
+   234    22x              if (!$this->streams->holds($id)) {
+   235    11x                  unset($this->stops[$id]);
    236                     }
    237                 }
    238             }
    239
+   240   406x      private function sending(int $id): ?SendStream
    241             {
    242                 try {
+   243   406x              if ($this->streams->known($id)) {
+   244   406x                  return $this->streams->send($id);
    245                     }
+   246     1x          } catch (ProtocolError) {
    247                 }
    248
+   249     3x          throw new LogicException(\sprintf('Stream %d is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.', $id));
    250             }
    251
+   252   399x      private function receiving(int $id): ?ReceiveStream
    253             {
    254                 try {
+   255   399x              return $this->streams->known($id) ? $this->streams->receive($id) : null;
+   256     2x          } catch (ProtocolError) {
+   257     2x              throw new LogicException(\sprintf('Stream %d is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.', $id));
    258                 }
    259             }
    260
+   261   416x      private function opened(?int $id): ?int
    262             {
+   263   416x          $this->flow();
    264
+   265   416x          return $id;
    266             }
    267
+   268   139x      private function queue(?object ...$frames): void
    269             {
+   270   139x          foreach ($frames as $frame) {
+   271   139x              if ($frame !== null) {
+   272   129x                  $this->space->queue($frame);
    273                     }
    274                 }
    275             }
    276         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
