[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Transfer.php`

# `packages/http-client/src/Internal/Quic/Php/Transfer.php`

**100.0%** of lines covered: 84 of 84.

[View on GitHub](https://github.com/psr-components/psr-components/blob/cf5e771d2c6c8cd896e11f14e4b8984d75cd52f0/packages/http-client/src/Internal/Quic/Php/Transfer.php) at `cf5e771`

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
+    34   513x      public function __construct(private readonly TransportParameters $local, private readonly PacketSpace $space, private readonly ConnectionIds $cids)
     35             {
+    36   513x          $this->streams = new Streams(Role::Client, $local, new TransportParameters());
     37             }
     38
+    39   457x      public function establish(TransportParameters $peer): void
     40             {
+    41   457x          $this->streams = new Streams(Role::Client, $this->local, $peer);
     42             }
     43
+    44   335x      public function openBidirectional(): ?int
     45             {
+    46   335x          return $this->opened($this->streams->openBidirectional());
     47             }
     48
+    49   244x      public function availableBidirectional(): int
     50             {
+    51   244x          return $this->streams->availableBidirectional();
     52             }
     53
+    54   246x      public function openUnidirectional(): ?int
     55             {
+    56   246x          return $this->opened($this->streams->openUnidirectional());
     57             }
     58
+    59   334x      public function write(int $id, string $bytes, bool $fin): int
     60             {
+    61   334x          $written = $this->sending($id)?->write($bytes, $fin) ?? 0;
+    62   332x          $this->active[$id] = true;
+    63   332x          $this->flow();
     64
+    65   332x          return $written;
     66             }
     67
+    68    14x      public function writable(int $id): int
     69             {
+    70    14x          return $this->sending($id)?->writable() ?? 0;
     71             }
     72
+    73   318x      public function read(int $id): string
     74             {
+    75   318x          $bytes = $this->receiving($id)?->read() ?? '';
+    76   317x          $this->flow();
     77
+    78   317x          return $bytes;
     79             }
     80
+    81   314x      public function finished(int $id): bool
     82             {
+    83   314x          return $this->streams->known($id) && ($this->receiving($id)?->finished() ?? true);
     84             }
     85
     86             /**
     87              * @return list<int>
     88              */
+    89   253x      public function incoming(): array
     90             {
+    91   253x          return $this->streams->incoming();
     92             }
     93
+    94   265x      public function resetReceived(int $id): ?int
     95             {
+    96   265x          return $this->receiving($id)?->resetCode();
     97             }
     98
+    99   247x      public function stopReceived(int $id): ?int
    100             {
+   101   247x          return $this->stops[$id] ?? null;
    102             }
    103
+   104    47x      public function reset(int $id, int $code): void
    105             {
+   106    47x          $this->queue($this->sending($id)?->reset($code));
+   107    47x          $this->flow();
    108             }
    109
+   110    56x      public function stop(int $id, int $code): void
    111             {
+   112    56x          $this->queue($this->receiving($id)?->stop($code));
+   113    56x          $this->flow();
    114             }
    115
+   116   350x      public function frame(object $frame): void
    117             {
+   118   350x          if ($frame instanceof Stream) {
+   119   329x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->data($frame) ?? 0);
+   120    97x          } elseif ($frame instanceof ResetStream) {
+   121    45x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->reset($frame) ?? 0);
+   122    60x          } elseif ($frame instanceof StopSending) {
+   123    13x              $stream = $this->streams->send($frame->streamId);
    124
+   125    13x              if ($stream instanceof SendStream) {
+   126    13x                  $this->stops[$frame->streamId] ??= $frame->errorCode;
+   127    13x                  $this->queue($stream->stopped($frame->errorCode));
    128                     }
+   129    48x          } elseif ($frame instanceof MaxData) {
+   130    10x              $this->streams->maxData($frame);
+   131    47x          } elseif ($frame instanceof MaxStreamData) {
+   132    13x              $this->streams->send($frame->streamId)?->credit($frame->maximum);
+   133    35x          } elseif ($frame instanceof MaxStreams) {
+   134    10x              $this->streams->maxStreams($frame);
+   135    31x          } elseif ($frame instanceof StreamDataBlocked) {
+   136     4x              $this->streams->receive($frame->streamId);
+   137    28x          } elseif ($frame instanceof NewConnectionId) {
+   138     3x              $this->queue(...$this->cids->add($frame));
+   139    25x          } elseif ($frame instanceof PathChallenge) {
+   140     3x              $this->queue(new PathResponse($frame->data));
    141                 }
    142             }
    143
+   144   323x      public function acked(object $frame): void
    145             {
+   146   323x          if ($frame instanceof Stream) {
+   147   305x              $this->streams->send($frame->streamId)?->acked($frame->offset, \strlen($frame->data), $frame->fin);
+   148    79x          } elseif ($frame instanceof ResetStream) {
+   149    17x              $this->streams->send($frame->streamId)?->resetAcknowledged();
+   150    73x          } elseif ($frame instanceof RetireConnectionId) {
+   151     3x              $this->cids->retirementAcked($frame->sequence);
    152                 }
    153             }
    154
+   155    48x      public function lost(object $frame): void
    156             {
+   157    48x          if ($frame instanceof Stream) {
+   158    25x              $this->streams->send($frame->streamId)?->lost($frame->offset, \strlen($frame->data), $frame->fin);
+   159    25x              $this->active = [$frame->streamId => true] + $this->active;
+   160    38x          } elseif ($frame instanceof MaxData || $frame instanceof MaxStreamData || $frame instanceof MaxStreams) {
+   161     6x              $this->queue($this->streams->current($frame));
+   162    32x          } elseif ($frame instanceof ResetStream) {
+   163     4x              $this->queue($this->streams->send($frame->streamId)?->lostReset());
+   164    28x          } elseif ($frame instanceof StopSending) {
+   165     9x              $this->queue($this->streams->receive($frame->streamId)?->lostStop());
+   166    20x          } elseif (!$frame instanceof Ack && !$frame instanceof PathResponse) {
+   167     5x              $this->queue($frame);
    168                 }
    169             }
    170
+   171   443x      public function nextStream(int $room): ?Stream
    172             {
+   173   443x          foreach (array_keys($this->active) as $id) {
+   174   320x              unset($this->active[$id]);
+   175   320x              $frame = $this->streams->send($id)?->next($room);
    176
+   177   320x              if ($frame instanceof Stream) {
+   178   319x                  $this->active[$id] = true;
    179
+   180   319x                  return $frame;
    181                     }
    182                 }
    183
+   184   443x          return null;
    185             }
    186
+   187   466x      public function flow(): void
    188             {
+   189   466x          foreach ([...$this->streams->updates(), ...$this->streams->blocked()] as $frame) {
+   190    45x              $this->queue($frame);
    191                 }
    192
+   193   466x          $this->forgetStops();
    194             }
    195
+   196   466x      private function forgetStops(): void
    197             {
+   198   466x          foreach (array_keys($this->stops) as $id) {
+   199    13x              if (!$this->streams->holds($id)) {
+   200     7x                  unset($this->stops[$id]);
    201                     }
    202                 }
    203             }
    204
+   205   334x      private function sending(int $id): ?SendStream
    206             {
    207                 try {
+   208   334x              if ($this->streams->known($id)) {
+   209   334x                  return $this->streams->send($id);
    210                     }
+   211     1x          } catch (ProtocolError) {
    212                 }
    213
+   214     2x          throw new LogicException(\sprintf('Stream %d is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.', $id));
    215             }
    216
+   217   332x      private function receiving(int $id): ?ReceiveStream
    218             {
    219                 try {
+   220   332x              return $this->streams->known($id) ? $this->streams->receive($id) : null;
+   221     1x          } catch (ProtocolError) {
+   222     1x              throw new LogicException(\sprintf('Stream %d is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.', $id));
    223                 }
    224             }
    225
+   226   342x      private function opened(?int $id): ?int
    227             {
+   228   342x          $this->flow();
    229
+   230   342x          return $id;
    231             }
    232
+   233   113x      private function queue(?object ...$frames): void
    234             {
+   235   113x          foreach ($frames as $frame) {
+   236   113x              if ($frame !== null) {
+   237   105x                  $this->space->queue($frame);
    238                     }
    239                 }
    240             }
    241         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
