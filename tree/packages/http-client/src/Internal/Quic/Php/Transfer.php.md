[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Transfer.php`

# `packages/http-client/src/Internal/Quic/Php/Transfer.php`

**100.0%** of lines covered: 103 of 103.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/http-client/src/Internal/Quic/Php/Transfer.php) at `b4c370c`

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
+    38   672x      public function __construct(private readonly TransportParameters $local, private readonly PacketSpace $space, private readonly ConnectionIds $cids)
     39             {
+    40   672x          $this->streams = new Streams(Role::Client, $local, new TransportParameters());
     41             }
     42
+    43   567x      public function establish(TransportParameters $peer): void
     44             {
+    45   567x          $this->streams = new Streams(Role::Client, $this->local, $peer);
     46             }
     47
+    48   421x      public function openBidirectional(): ?int
     49             {
+    50   421x          return $this->opened($this->streams->openBidirectional());
     51             }
     52
+    53   293x      public function availableBidirectional(): int
     54             {
+    55   293x          return $this->streams->availableBidirectional();
     56             }
     57
+    58   296x      public function openUnidirectional(): ?int
     59             {
+    60   296x          return $this->opened($this->streams->openUnidirectional());
     61             }
     62
+    63   419x      public function write(int $id, string $bytes, bool $fin): int
     64             {
+    65   419x          $stream = $this->sending($id);
+    66   417x          $written = 0;
     67
+    68   417x          if ($stream instanceof SendStream) {
+    69   417x              $room = self::SEND_BUFFER - $this->held;
+    70   417x              $whole = \strlen($bytes) <= $room;
+    71   417x              $written = $stream->write($whole ? $bytes : substr($bytes, 0, $room), $fin && $whole);
+    72   417x              $this->held += $written;
     73                 }
     74
+    75   417x          $this->active[$id] = true;
+    76   417x          $this->flow();
     77
+    78   417x          return $written;
     79             }
     80
+    81    25x      public function writable(int $id): int
     82             {
+    83    25x          return min($this->sending($id)?->writable() ?? 0, self::SEND_BUFFER - $this->held);
     84             }
     85
+    86   395x      public function read(int $id): string
     87             {
+    88   395x          $bytes = $this->receiving($id)?->read() ?? '';
+    89   393x          $this->flow();
     90
+    91   393x          return $bytes;
     92             }
     93
+    94   387x      public function finished(int $id): bool
     95             {
+    96   387x          return $this->streams->known($id) && ($this->receiving($id)?->finished() ?? true);
     97             }
     98
     99             /**
    100              * @return list<int>
    101              */
+   102   306x      public function incoming(): array
    103             {
+   104   306x          return $this->streams->incoming();
    105             }
    106
+   107   317x      public function resetReceived(int $id): ?int
    108             {
+   109   317x          return $this->receiving($id)?->resetCode();
    110             }
    111
+   112    21x      public function resetFinalSize(int $id): ?int
    113             {
+   114    21x          return $this->receiving($id)?->resetFinalSize();
    115             }
    116
+   117   295x      public function stopReceived(int $id): ?int
    118             {
+   119   295x          return $this->stops[$id] ?? null;
    120             }
    121
+   122    63x      public function reset(int $id, int $code): void
    123             {
+   124    63x          $stream = $this->sending($id);
    125
+   126    63x          if ($stream instanceof SendStream) {
+   127    51x              $held = $stream->unacknowledged();
+   128    51x              $this->queue($stream->reset($code));
+   129    51x              $this->held -= $held - $stream->unacknowledged();
    130                 }
    131
+   132    63x          $this->flow();
    133             }
    134
+   135    69x      public function stop(int $id, int $code): void
    136             {
+   137    69x          $this->queue($this->receiving($id)?->stop($code));
+   138    69x          $this->flow();
    139             }
    140
+   141   441x      public function frame(object $frame): void
    142             {
+   143   441x          if ($frame instanceof Stream) {
+   144   409x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->data($frame) ?? 0);
+   145   138x          } elseif ($frame instanceof ResetStream) {
+   146    68x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->reset($frame) ?? 0);
+   147    85x          } elseif ($frame instanceof StopSending) {
+   148    22x              $stream = $this->streams->send($frame->streamId);
    149
+   150    22x              if ($stream instanceof SendStream) {
+   151    22x                  $this->stops[$frame->streamId] ??= $frame->errorCode;
+   152    22x                  $held = $stream->unacknowledged();
+   153    22x                  $this->queue($stream->stopped($frame->errorCode));
+   154    22x                  $this->held -= $held - $stream->unacknowledged();
    155                     }
+   156    67x          } elseif ($frame instanceof MaxData) {
+   157    14x              $this->streams->maxData($frame);
+   158    66x          } elseif ($frame instanceof MaxStreamData) {
+   159    18x              $this->streams->send($frame->streamId)?->credit($frame->maximum);
+   160    52x          } elseif ($frame instanceof MaxStreams) {
+   161    14x              $this->streams->maxStreams($frame);
+   162    46x          } elseif ($frame instanceof StreamDataBlocked) {
+   163     8x              $this->streams->receive($frame->streamId);
+   164    42x          } elseif ($frame instanceof NewConnectionId) {
+   165     6x              $this->queue(...$this->cids->add($frame));
+   166    39x          } elseif ($frame instanceof PathChallenge) {
+   167     6x              $this->queue(new PathResponse($frame->data));
    168                 }
    169             }
    170
+   171   397x      public function acked(object $frame): void
    172             {
+   173   397x          if ($frame instanceof Stream) {
+   174   375x              $stream = $this->streams->send($frame->streamId);
    175
+   176   375x              if ($stream instanceof SendStream) {
+   177   375x                  $held = $stream->unacknowledged();
+   178   375x                  $stream->acked($frame->offset, \strlen($frame->data), $frame->fin);
+   179   375x                  $this->held -= $held - $stream->unacknowledged();
    180                     }
+   181    94x          } elseif ($frame instanceof ResetStream) {
+   182    22x              $this->streams->send($frame->streamId)?->resetAcknowledged();
+   183    87x          } elseif ($frame instanceof StopSending) {
+   184    37x              $this->streams->receive($frame->streamId)?->stopAcknowledged();
+   185    55x          } elseif ($frame instanceof RetireConnectionId) {
+   186     3x              $this->cids->retirementAcked($frame->sequence);
    187                 }
    188             }
    189
+   190    80x      public function lost(object $frame): void
    191             {
+   192    80x          if ($frame instanceof Stream) {
+   193    43x              $this->streams->send($frame->streamId)?->lost($frame->offset, \strlen($frame->data), $frame->fin);
+   194    43x              $this->active = [$frame->streamId => true] + $this->active;
+   195    57x          } elseif ($frame instanceof MaxData || $frame instanceof MaxStreamData || $frame instanceof MaxStreams) {
+   196     9x              $this->queue($this->streams->current($frame));
+   197    51x          } elseif ($frame instanceof ResetStream) {
+   198     4x              $this->queue($this->streams->send($frame->streamId)?->lostReset());
+   199    47x          } elseif ($frame instanceof StopSending) {
+   200    12x              $this->queue($this->streams->receive($frame->streamId)?->lostStop());
+   201    36x          } elseif (!$frame instanceof Ack && !$frame instanceof PathResponse) {
+   202     6x              $this->queue($frame);
    203                 }
    204             }
    205
+   206   548x      public function nextStream(int $room): ?Stream
    207             {
+   208   548x          foreach (array_keys($this->active) as $id) {
+   209   400x              unset($this->active[$id]);
+   210   400x              $frame = $this->streams->send($id)?->next($room);
    211
+   212   400x              if ($frame instanceof Stream) {
+   213   399x                  $this->active[$id] = true;
    214
+   215   399x                  return $frame;
    216                     }
    217                 }
    218
+   219   548x          return null;
    220             }
    221
+   222   591x      public function flow(): void
    223             {
+   224   591x          foreach ([...$this->streams->updates(), ...$this->streams->blocked()] as $frame) {
+   225    60x              $this->queue($frame);
    226                 }
    227
+   228   591x          $this->forgetStops();
    229             }
    230
+   231   591x      private function forgetStops(): void
    232             {
+   233   591x          foreach (array_keys($this->stops) as $id) {
+   234    22x              if (!$this->streams->holds($id)) {
+   235    11x                  unset($this->stops[$id]);
    236                     }
    237                 }
    238             }
    239
+   240   419x      private function sending(int $id): ?SendStream
    241             {
    242                 try {
+   243   419x              if ($this->streams->known($id)) {
+   244   419x                  return $this->streams->send($id);
    245                     }
+   246     1x          } catch (ProtocolError) {
    247                 }
    248
+   249     3x          throw new LogicException(\sprintf('Stream %d is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.', $id));
    250             }
    251
+   252   413x      private function receiving(int $id): ?ReceiveStream
    253             {
    254                 try {
+   255   413x              return $this->streams->known($id) ? $this->streams->receive($id) : null;
+   256     2x          } catch (ProtocolError $e) {
+   257     2x              throw new LogicException(\sprintf('Stream %d is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.', $id), previous: $e);
    258                 }
    259             }
    260
+   261   430x      private function opened(?int $id): ?int
    262             {
+   263   430x          $this->flow();
    264
+   265   430x          return $id;
    266             }
    267
+   268   146x      private function queue(?object ...$frames): void
    269             {
+   270   146x          foreach ($frames as $frame) {
+   271   146x              if ($frame !== null) {
+   272   136x                  $this->space->queue($frame);
    273                     }
    274                 }
    275             }
    276         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
