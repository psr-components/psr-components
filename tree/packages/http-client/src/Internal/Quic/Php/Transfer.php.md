[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Transfer.php`

# `packages/http-client/src/Internal/Quic/Php/Transfer.php`

**100.0%** of lines covered: 101 of 101.

[View on GitHub](https://github.com/psr-components/psr-components/blob/01e106bcd634cb750b5b3bd62604ba6210bdccf6/packages/http-client/src/Internal/Quic/Php/Transfer.php) at `01e106b`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    38   612x      public function __construct(private readonly TransportParameters $local, private readonly PacketSpace $space, private readonly ConnectionIds $cids)
     39             {
+    40   612x          $this->streams = new Streams(Role::Client, $local, new TransportParameters());
     41             }
     42
+    43   534x      public function establish(TransportParameters $peer): void
     44             {
+    45   534x          $this->streams = new Streams(Role::Client, $this->local, $peer);
     46             }
     47
+    48   399x      public function openBidirectional(): ?int
     49             {
+    50   399x          return $this->opened($this->streams->openBidirectional());
     51             }
     52
+    53   279x      public function availableBidirectional(): int
     54             {
+    55   279x          return $this->streams->availableBidirectional();
     56             }
     57
+    58   281x      public function openUnidirectional(): ?int
     59             {
+    60   281x          return $this->opened($this->streams->openUnidirectional());
     61             }
     62
+    63   396x      public function write(int $id, string $bytes, bool $fin): int
     64             {
+    65   396x          $stream = $this->sending($id);
+    66   394x          $written = 0;
     67
+    68   394x          if ($stream instanceof SendStream) {
+    69   394x              $room = self::SEND_BUFFER - $this->held;
+    70   394x              $whole = \strlen($bytes) <= $room;
+    71   394x              $written = $stream->write($whole ? $bytes : substr($bytes, 0, $room), $fin && $whole);
+    72   394x              $this->held += $written;
     73                 }
     74
+    75   394x          $this->active[$id] = true;
+    76   394x          $this->flow();
     77
+    78   394x          return $written;
     79             }
     80
+    81    25x      public function writable(int $id): int
     82             {
+    83    25x          return min($this->sending($id)?->writable() ?? 0, self::SEND_BUFFER - $this->held);
     84             }
     85
+    86   375x      public function read(int $id): string
     87             {
+    88   375x          $bytes = $this->receiving($id)?->read() ?? '';
+    89   373x          $this->flow();
     90
+    91   373x          return $bytes;
     92             }
     93
+    94   368x      public function finished(int $id): bool
     95             {
+    96   368x          return $this->streams->known($id) && ($this->receiving($id)?->finished() ?? true);
     97             }
     98
     99             /**
    100              * @return list<int>
    101              */
+   102   291x      public function incoming(): array
    103             {
+   104   291x          return $this->streams->incoming();
    105             }
    106
+   107   304x      public function resetReceived(int $id): ?int
    108             {
+   109   304x          return $this->receiving($id)?->resetCode();
    110             }
    111
+   112    21x      public function resetFinalSize(int $id): ?int
    113             {
+   114    21x          return $this->receiving($id)?->resetFinalSize();
    115             }
    116
+   117   281x      public function stopReceived(int $id): ?int
    118             {
+   119   281x          return $this->stops[$id] ?? null;
    120             }
    121
+   122    57x      public function reset(int $id, int $code): void
    123             {
+   124    57x          $stream = $this->sending($id);
    125
+   126    57x          if ($stream instanceof SendStream) {
+   127    46x              $held = $stream->unacknowledged();
+   128    46x              $this->queue($stream->reset($code));
+   129    46x              $this->held -= $held - $stream->unacknowledged();
    130                 }
    131
+   132    57x          $this->flow();
    133             }
    134
+   135    60x      public function stop(int $id, int $code): void
    136             {
+   137    60x          $this->queue($this->receiving($id)?->stop($code));
+   138    60x          $this->flow();
    139             }
    140
+   141   415x      public function frame(object $frame): void
    142             {
+   143   415x          if ($frame instanceof Stream) {
+   144   387x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->data($frame) ?? 0);
+   145   132x          } elseif ($frame instanceof ResetStream) {
+   146    66x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->reset($frame) ?? 0);
+   147    81x          } elseif ($frame instanceof StopSending) {
+   148    22x              $stream = $this->streams->send($frame->streamId);
    149
+   150    22x              if ($stream instanceof SendStream) {
+   151    22x                  $this->stops[$frame->streamId] ??= $frame->errorCode;
+   152    22x                  $held = $stream->unacknowledged();
+   153    22x                  $this->queue($stream->stopped($frame->errorCode));
+   154    22x                  $this->held -= $held - $stream->unacknowledged();
    155                     }
+   156    63x          } elseif ($frame instanceof MaxData) {
+   157    14x              $this->streams->maxData($frame);
+   158    62x          } elseif ($frame instanceof MaxStreamData) {
+   159    18x              $this->streams->send($frame->streamId)?->credit($frame->maximum);
+   160    48x          } elseif ($frame instanceof MaxStreams) {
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
+   171   378x      public function acked(object $frame): void
    172             {
+   173   378x          if ($frame instanceof Stream) {
+   174   358x              $stream = $this->streams->send($frame->streamId);
    175
+   176   358x              if ($stream instanceof SendStream) {
+   177   358x                  $held = $stream->unacknowledged();
+   178   358x                  $stream->acked($frame->offset, \strlen($frame->data), $frame->fin);
+   179   358x                  $this->held -= $held - $stream->unacknowledged();
    180                     }
+   181    91x          } elseif ($frame instanceof ResetStream) {
+   182    23x              $this->streams->send($frame->streamId)?->resetAcknowledged();
+   183    84x          } elseif ($frame instanceof RetireConnectionId) {
+   184     3x              $this->cids->retirementAcked($frame->sequence);
    185                 }
    186             }
    187
+   188    63x      public function lost(object $frame): void
    189             {
+   190    63x          if ($frame instanceof Stream) {
+   191    33x              $this->streams->send($frame->streamId)?->lost($frame->offset, \strlen($frame->data), $frame->fin);
+   192    33x              $this->active = [$frame->streamId => true] + $this->active;
+   193    48x          } elseif ($frame instanceof MaxData || $frame instanceof MaxStreamData || $frame instanceof MaxStreams) {
+   194     5x              $this->queue($this->streams->current($frame));
+   195    43x          } elseif ($frame instanceof ResetStream) {
+   196     4x              $this->queue($this->streams->send($frame->streamId)?->lostReset());
+   197    39x          } elseif ($frame instanceof StopSending) {
+   198     9x              $this->queue($this->streams->receive($frame->streamId)?->lostStop());
+   199    31x          } elseif (!$frame instanceof Ack && !$frame instanceof PathResponse) {
+   200     5x              $this->queue($frame);
    201                 }
    202             }
    203
+   204   518x      public function nextStream(int $room): ?Stream
    205             {
+   206   518x          foreach (array_keys($this->active) as $id) {
+   207   380x              unset($this->active[$id]);
+   208   380x              $frame = $this->streams->send($id)?->next($room);
    209
+   210   380x              if ($frame instanceof Stream) {
+   211   379x                  $this->active[$id] = true;
    212
+   213   379x                  return $frame;
    214                     }
    215                 }
    216
+   217   518x          return null;
    218             }
    219
+   220   554x      public function flow(): void
    221             {
+   222   554x          foreach ([...$this->streams->updates(), ...$this->streams->blocked()] as $frame) {
+   223    59x              $this->queue($frame);
    224                 }
    225
+   226   554x          $this->forgetStops();
    227             }
    228
+   229   554x      private function forgetStops(): void
    230             {
+   231   554x          foreach (array_keys($this->stops) as $id) {
+   232    22x              if (!$this->streams->holds($id)) {
+   233    11x                  unset($this->stops[$id]);
    234                     }
    235                 }
    236             }
    237
+   238   396x      private function sending(int $id): ?SendStream
    239             {
    240                 try {
+   241   396x              if ($this->streams->known($id)) {
+   242   396x                  return $this->streams->send($id);
    243                     }
+   244     1x          } catch (ProtocolError) {
    245                 }
    246
+   247     3x          throw new LogicException(\sprintf('Stream %d is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.', $id));
    248             }
    249
+   250   390x      private function receiving(int $id): ?ReceiveStream
    251             {
    252                 try {
+   253   390x              return $this->streams->known($id) ? $this->streams->receive($id) : null;
+   254     2x          } catch (ProtocolError) {
+   255     2x              throw new LogicException(\sprintf('Stream %d is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.', $id));
    256                 }
    257             }
    258
+   259   406x      private function opened(?int $id): ?int
    260             {
+   261   406x          $this->flow();
    262
+   263   406x          return $id;
    264             }
    265
+   266   136x      private function queue(?object ...$frames): void
    267             {
+   268   136x          foreach ($frames as $frame) {
+   269   136x              if ($frame !== null) {
+   270   127x                  $this->space->queue($frame);
    271                     }
    272                 }
    273             }
    274         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
