[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Transfer.php`

# `packages/http-client/src/Internal/Quic/Php/Transfer.php`

**100.0%** of lines covered: 100 of 100.

[View on GitHub](https://github.com/psr-components/psr-components/blob/f85633d4613a862d462449357137e9d9d8c6650d/packages/http-client/src/Internal/Quic/Php/Transfer.php) at `f85633d`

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
+    38   577x      public function __construct(private readonly TransportParameters $local, private readonly PacketSpace $space, private readonly ConnectionIds $cids)
     39             {
+    40   577x          $this->streams = new Streams(Role::Client, $local, new TransportParameters());
     41             }
     42
+    43   505x      public function establish(TransportParameters $peer): void
     44             {
+    45   505x          $this->streams = new Streams(Role::Client, $this->local, $peer);
     46             }
     47
+    48   376x      public function openBidirectional(): ?int
     49             {
+    50   376x          return $this->opened($this->streams->openBidirectional());
     51             }
     52
+    53   265x      public function availableBidirectional(): int
     54             {
+    55   265x          return $this->streams->availableBidirectional();
     56             }
     57
+    58   267x      public function openUnidirectional(): ?int
     59             {
+    60   267x          return $this->opened($this->streams->openUnidirectional());
     61             }
     62
+    63   375x      public function write(int $id, string $bytes, bool $fin): int
     64             {
+    65   375x          $stream = $this->sending($id);
+    66   373x          $written = 0;
     67
+    68   373x          if ($stream instanceof SendStream) {
+    69   373x              $room = self::SEND_BUFFER - $this->held;
+    70   373x              $whole = \strlen($bytes) <= $room;
+    71   373x              $written = $stream->write($whole ? $bytes : substr($bytes, 0, $room), $fin && $whole);
+    72   373x              $this->held += $written;
     73                 }
     74
+    75   373x          $this->active[$id] = true;
+    76   373x          $this->flow();
     77
+    78   373x          return $written;
     79             }
     80
+    81    24x      public function writable(int $id): int
     82             {
+    83    24x          return min($this->sending($id)?->writable() ?? 0, self::SEND_BUFFER - $this->held);
     84             }
     85
+    86   355x      public function read(int $id): string
     87             {
+    88   355x          $bytes = $this->receiving($id)?->read() ?? '';
+    89   353x          $this->flow();
     90
+    91   353x          return $bytes;
     92             }
     93
+    94   348x      public function finished(int $id): bool
     95             {
+    96   348x          return $this->streams->known($id) && ($this->receiving($id)?->finished() ?? true);
     97             }
     98
     99             /**
    100              * @return list<int>
    101              */
+   102   275x      public function incoming(): array
    103             {
+   104   275x          return $this->streams->incoming();
    105             }
    106
+   107   288x      public function resetReceived(int $id): ?int
    108             {
+   109   288x          return $this->receiving($id)?->resetCode();
    110             }
    111
+   112   267x      public function stopReceived(int $id): ?int
    113             {
+   114   267x          return $this->stops[$id] ?? null;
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
+   130    59x      public function stop(int $id, int $code): void
    131             {
+   132    59x          $this->queue($this->receiving($id)?->stop($code));
+   133    59x          $this->flow();
    134             }
    135
+   136   390x      public function frame(object $frame): void
    137             {
+   138   390x          if ($frame instanceof Stream) {
+   139   367x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->data($frame) ?? 0);
+   140   119x          } elseif ($frame instanceof ResetStream) {
+   141    58x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->reset($frame) ?? 0);
+   142    73x          } elseif ($frame instanceof StopSending) {
+   143    19x              $stream = $this->streams->send($frame->streamId);
    144
+   145    19x              if ($stream instanceof SendStream) {
+   146    19x                  $this->stops[$frame->streamId] ??= $frame->errorCode;
+   147    19x                  $held = $stream->unacknowledged();
+   148    19x                  $this->queue($stream->stopped($frame->errorCode));
+   149    19x                  $this->held -= $held - $stream->unacknowledged();
    150                     }
+   151    55x          } elseif ($frame instanceof MaxData) {
+   152    11x              $this->streams->maxData($frame);
+   153    54x          } elseif ($frame instanceof MaxStreamData) {
+   154    15x              $this->streams->send($frame->streamId)?->credit($frame->maximum);
+   155    40x          } elseif ($frame instanceof MaxStreams) {
+   156    11x              $this->streams->maxStreams($frame);
+   157    35x          } elseif ($frame instanceof StreamDataBlocked) {
+   158     5x              $this->streams->receive($frame->streamId);
+   159    31x          } elseif ($frame instanceof NewConnectionId) {
+   160     3x              $this->queue(...$this->cids->add($frame));
+   161    28x          } elseif ($frame instanceof PathChallenge) {
+   162     3x              $this->queue(new PathResponse($frame->data));
    163                 }
    164             }
    165
+   166   361x      public function acked(object $frame): void
    167             {
+   168   361x          if ($frame instanceof Stream) {
+   169   342x              $stream = $this->streams->send($frame->streamId);
    170
+   171   342x              if ($stream instanceof SendStream) {
+   172   342x                  $held = $stream->unacknowledged();
+   173   342x                  $stream->acked($frame->offset, \strlen($frame->data), $frame->fin);
+   174   342x                  $this->held -= $held - $stream->unacknowledged();
    175                     }
+   176    90x          } elseif ($frame instanceof ResetStream) {
+   177    22x              $this->streams->send($frame->streamId)?->resetAcknowledged();
+   178    83x          } elseif ($frame instanceof RetireConnectionId) {
+   179     3x              $this->cids->retirementAcked($frame->sequence);
    180                 }
    181             }
    182
+   183    57x      public function lost(object $frame): void
    184             {
+   185    57x          if ($frame instanceof Stream) {
+   186    31x              $this->streams->send($frame->streamId)?->lost($frame->offset, \strlen($frame->data), $frame->fin);
+   187    31x              $this->active = [$frame->streamId => true] + $this->active;
+   188    43x          } elseif ($frame instanceof MaxData || $frame instanceof MaxStreamData || $frame instanceof MaxStreams) {
+   189     5x              $this->queue($this->streams->current($frame));
+   190    38x          } elseif ($frame instanceof ResetStream) {
+   191     4x              $this->queue($this->streams->send($frame->streamId)?->lostReset());
+   192    34x          } elseif ($frame instanceof StopSending) {
+   193     9x              $this->queue($this->streams->receive($frame->streamId)?->lostStop());
+   194    26x          } elseif (!$frame instanceof Ack && !$frame instanceof PathResponse) {
+   195     5x              $this->queue($frame);
    196                 }
    197             }
    198
+   199   489x      public function nextStream(int $room): ?Stream
    200             {
+   201   489x          foreach (array_keys($this->active) as $id) {
+   202   359x              unset($this->active[$id]);
+   203   359x              $frame = $this->streams->send($id)?->next($room);
    204
+   205   359x              if ($frame instanceof Stream) {
+   206   358x                  $this->active[$id] = true;
    207
+   208   358x                  return $frame;
    209                     }
    210                 }
    211
+   212   489x          return null;
    213             }
    214
+   215   521x      public function flow(): void
    216             {
+   217   521x          foreach ([...$this->streams->updates(), ...$this->streams->blocked()] as $frame) {
+   218    59x              $this->queue($frame);
    219                 }
    220
+   221   521x          $this->forgetStops();
    222             }
    223
+   224   521x      private function forgetStops(): void
    225             {
+   226   521x          foreach (array_keys($this->stops) as $id) {
+   227    19x              if (!$this->streams->holds($id)) {
+   228    11x                  unset($this->stops[$id]);
    229                     }
    230                 }
    231             }
    232
+   233   375x      private function sending(int $id): ?SendStream
    234             {
    235                 try {
+   236   375x              if ($this->streams->known($id)) {
+   237   375x                  return $this->streams->send($id);
    238                     }
+   239     1x          } catch (ProtocolError) {
    240                 }
    241
+   242     3x          throw new LogicException(\sprintf('Stream %d is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.', $id));
    243             }
    244
+   245   369x      private function receiving(int $id): ?ReceiveStream
    246             {
    247                 try {
+   248   369x              return $this->streams->known($id) ? $this->streams->receive($id) : null;
+   249     2x          } catch (ProtocolError) {
+   250     2x              throw new LogicException(\sprintf('Stream %d is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.', $id));
    251                 }
    252             }
    253
+   254   383x      private function opened(?int $id): ?int
    255             {
+   256   383x          $this->flow();
    257
+   258   383x          return $id;
    259             }
    260
+   261   132x      private function queue(?object ...$frames): void
    262             {
+   263   132x          foreach ($frames as $frame) {
+   264   132x              if ($frame !== null) {
+   265   123x                  $this->space->queue($frame);
    266                     }
    267                 }
    268             }
    269         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
