[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Transfer.php`

# `packages/http-client/src/Internal/Quic/Php/Transfer.php`

**100.0%** of lines covered: 84 of 84.

[View on GitHub](https://github.com/psr-components/psr-components/blob/6c618952a4ea398a32f6e4a07089384ab1caec5e/packages/http-client/src/Internal/Quic/Php/Transfer.php) at `6c61895`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
     26             private Streams $streams;
     27
     28             /** @var array<int, true> */
     29             private array $active = [];
     30
     31             /** @var array<int, int> */
     32             private array $stops = [];
     33
+    34   552x      public function __construct(private readonly TransportParameters $local, private readonly PacketSpace $space, private readonly ConnectionIds $cids)
     35             {
+    36   552x          $this->streams = new Streams(Role::Client, $local, new TransportParameters());
     37             }
     38
+    39   483x      public function establish(TransportParameters $peer): void
     40             {
+    41   483x          $this->streams = new Streams(Role::Client, $this->local, $peer);
     42             }
     43
+    44   355x      public function openBidirectional(): ?int
     45             {
+    46   355x          return $this->opened($this->streams->openBidirectional());
     47             }
     48
+    49   250x      public function availableBidirectional(): int
     50             {
+    51   250x          return $this->streams->availableBidirectional();
     52             }
     53
+    54   252x      public function openUnidirectional(): ?int
     55             {
+    56   252x          return $this->opened($this->streams->openUnidirectional());
     57             }
     58
+    59   354x      public function write(int $id, string $bytes, bool $fin): int
     60             {
+    61   354x          $written = $this->sending($id)?->write($bytes, $fin) ?? 0;
+    62   352x          $this->active[$id] = true;
+    63   352x          $this->flow();
     64
+    65   352x          return $written;
     66             }
     67
+    68    19x      public function writable(int $id): int
     69             {
+    70    19x          return $this->sending($id)?->writable() ?? 0;
     71             }
     72
+    73   338x      public function read(int $id): string
     74             {
+    75   338x          $bytes = $this->receiving($id)?->read() ?? '';
+    76   336x          $this->flow();
     77
+    78   336x          return $bytes;
     79             }
     80
+    81   331x      public function finished(int $id): bool
     82             {
+    83   331x          return $this->streams->known($id) && ($this->receiving($id)?->finished() ?? true);
     84             }
     85
     86             /**
     87              * @return list<int>
     88              */
+    89   260x      public function incoming(): array
     90             {
+    91   260x          return $this->streams->incoming();
     92             }
     93
+    94   272x      public function resetReceived(int $id): ?int
     95             {
+    96   272x          return $this->receiving($id)?->resetCode();
     97             }
     98
+    99   252x      public function stopReceived(int $id): ?int
    100             {
+   101   252x          return $this->stops[$id] ?? null;
    102             }
    103
+   104    53x      public function reset(int $id, int $code): void
    105             {
+   106    53x          $this->queue($this->sending($id)?->reset($code));
+   107    53x          $this->flow();
    108             }
    109
+   110    57x      public function stop(int $id, int $code): void
    111             {
+   112    57x          $this->queue($this->receiving($id)?->stop($code));
+   113    57x          $this->flow();
    114             }
    115
+   116   372x      public function frame(object $frame): void
    117             {
+   118   372x          if ($frame instanceof Stream) {
+   119   350x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->data($frame) ?? 0);
+   120   108x          } elseif ($frame instanceof ResetStream) {
+   121    49x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->reset($frame) ?? 0);
+   122    71x          } elseif ($frame instanceof StopSending) {
+   123    18x              $stream = $this->streams->send($frame->streamId);
    124
+   125    18x              if ($stream instanceof SendStream) {
+   126    18x                  $this->stops[$frame->streamId] ??= $frame->errorCode;
+   127    18x                  $this->queue($stream->stopped($frame->errorCode));
    128                     }
+   129    54x          } elseif ($frame instanceof MaxData) {
+   130    11x              $this->streams->maxData($frame);
+   131    53x          } elseif ($frame instanceof MaxStreamData) {
+   132    15x              $this->streams->send($frame->streamId)?->credit($frame->maximum);
+   133    39x          } elseif ($frame instanceof MaxStreams) {
+   134    11x              $this->streams->maxStreams($frame);
+   135    34x          } elseif ($frame instanceof StreamDataBlocked) {
+   136     5x              $this->streams->receive($frame->streamId);
+   137    30x          } elseif ($frame instanceof NewConnectionId) {
+   138     3x              $this->queue(...$this->cids->add($frame));
+   139    27x          } elseif ($frame instanceof PathChallenge) {
+   140     3x              $this->queue(new PathResponse($frame->data));
    141                 }
    142             }
    143
+   144   340x      public function acked(object $frame): void
    145             {
+   146   340x          if ($frame instanceof Stream) {
+   147   321x              $this->streams->send($frame->streamId)?->acked($frame->offset, \strlen($frame->data), $frame->fin);
+   148    90x          } elseif ($frame instanceof ResetStream) {
+   149    22x              $this->streams->send($frame->streamId)?->resetAcknowledged();
+   150    84x          } elseif ($frame instanceof RetireConnectionId) {
+   151     3x              $this->cids->retirementAcked($frame->sequence);
    152                 }
    153             }
    154
+   155    55x      public function lost(object $frame): void
    156             {
+   157    55x          if ($frame instanceof Stream) {
+   158    30x              $this->streams->send($frame->streamId)?->lost($frame->offset, \strlen($frame->data), $frame->fin);
+   159    30x              $this->active = [$frame->streamId => true] + $this->active;
+   160    41x          } elseif ($frame instanceof MaxData || $frame instanceof MaxStreamData || $frame instanceof MaxStreams) {
+   161     6x              $this->queue($this->streams->current($frame));
+   162    35x          } elseif ($frame instanceof ResetStream) {
+   163     4x              $this->queue($this->streams->send($frame->streamId)?->lostReset());
+   164    31x          } elseif ($frame instanceof StopSending) {
+   165     9x              $this->queue($this->streams->receive($frame->streamId)?->lostStop());
+   166    23x          } elseif (!$frame instanceof Ack && !$frame instanceof PathResponse) {
+   167     5x              $this->queue($frame);
    168                 }
    169             }
    170
+   171   469x      public function nextStream(int $room): ?Stream
    172             {
+   173   469x          foreach (array_keys($this->active) as $id) {
+   174   340x              unset($this->active[$id]);
+   175   340x              $frame = $this->streams->send($id)?->next($room);
    176
+   177   340x              if ($frame instanceof Stream) {
+   178   339x                  $this->active[$id] = true;
    179
+   180   339x                  return $frame;
    181                     }
    182                 }
    183
+   184   469x          return null;
    185             }
    186
+   187   496x      public function flow(): void
    188             {
+   189   496x          foreach ([...$this->streams->updates(), ...$this->streams->blocked()] as $frame) {
+   190    59x              $this->queue($frame);
    191                 }
    192
+   193   496x          $this->forgetStops();
    194             }
    195
+   196   496x      private function forgetStops(): void
    197             {
+   198   496x          foreach (array_keys($this->stops) as $id) {
+   199    18x              if (!$this->streams->holds($id)) {
+   200    11x                  unset($this->stops[$id]);
    201                     }
    202                 }
    203             }
    204
+   205   354x      private function sending(int $id): ?SendStream
    206             {
    207                 try {
+   208   354x              if ($this->streams->known($id)) {
+   209   354x                  return $this->streams->send($id);
    210                     }
+   211     1x          } catch (ProtocolError) {
    212                 }
    213
+   214     3x          throw new LogicException(\sprintf('Stream %d is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.', $id));
    215             }
    216
+   217   352x      private function receiving(int $id): ?ReceiveStream
    218             {
    219                 try {
+   220   352x              return $this->streams->known($id) ? $this->streams->receive($id) : null;
+   221     2x          } catch (ProtocolError) {
+   222     2x              throw new LogicException(\sprintf('Stream %d is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.', $id));
    223                 }
    224             }
    225
+   226   362x      private function opened(?int $id): ?int
    227             {
+   228   362x          $this->flow();
    229
+   230   362x          return $id;
    231             }
    232
+   233   128x      private function queue(?object ...$frames): void
    234             {
+   235   128x          foreach ($frames as $frame) {
+   236   128x              if ($frame !== null) {
+   237   119x                  $this->space->queue($frame);
    238                     }
    239                 }
    240             }
    241         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
