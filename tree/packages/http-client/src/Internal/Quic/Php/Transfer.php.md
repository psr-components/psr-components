[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Transfer.php`

# `packages/http-client/src/Internal/Quic/Php/Transfer.php`

**100.0%** of lines covered: 80 of 80.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4a5ccf33526c5fcd42569773039d4b91c673ebe/packages/http-client/src/Internal/Quic/Php/Transfer.php) at `b4a5ccf`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    34   483x      public function __construct(private readonly TransportParameters $local, private readonly PacketSpace $space, private readonly ConnectionIds $cids)
     35             {
+    36   483x          $this->streams = new Streams(Role::Client, $local, new TransportParameters());
     37             }
     38
+    39   427x      public function establish(TransportParameters $peer): void
     40             {
+    41   427x          $this->streams = new Streams(Role::Client, $this->local, $peer);
     42             }
     43
+    44   309x      public function openBidirectional(): ?int
     45             {
+    46   309x          return $this->opened($this->streams->openBidirectional());
     47             }
     48
+    49   236x      public function availableBidirectional(): int
     50             {
+    51   236x          return $this->streams->availableBidirectional();
     52             }
     53
+    54   236x      public function openUnidirectional(): ?int
     55             {
+    56   236x          return $this->opened($this->streams->openUnidirectional());
     57             }
     58
+    59   307x      public function write(int $id, string $bytes, bool $fin): int
     60             {
+    61   307x          $written = $this->sending($id)?->write($bytes, $fin) ?? 0;
+    62   305x          $this->active[$id] = true;
+    63   305x          $this->flow();
     64
+    65   305x          return $written;
     66             }
     67
+    68    14x      public function writable(int $id): int
     69             {
+    70    14x          return $this->sending($id)?->writable() ?? 0;
     71             }
     72
+    73   303x      public function read(int $id): string
     74             {
+    75   303x          $bytes = $this->receiving($id)?->read() ?? '';
+    76   302x          $this->flow();
     77
+    78   302x          return $bytes;
     79             }
     80
+    81   300x      public function finished(int $id): bool
     82             {
+    83   300x          return $this->streams->known($id) && ($this->receiving($id)?->finished() ?? true);
     84             }
     85
     86             /**
     87              * @return list<int>
     88              */
+    89   245x      public function incoming(): array
     90             {
+    91   245x          return $this->streams->incoming();
     92             }
     93
+    94   251x      public function resetReceived(int $id): ?int
     95             {
+    96   251x          return $this->receiving($id)?->resetCode();
     97             }
     98
+    99   239x      public function stopReceived(int $id): ?int
    100             {
+   101   239x          return $this->stops[$id] ?? null;
    102             }
    103
+   104    39x      public function reset(int $id, int $code): void
    105             {
+   106    39x          $this->queue($this->sending($id)?->reset($code));
+   107    39x          $this->flow();
    108             }
    109
+   110    42x      public function stop(int $id, int $code): void
    111             {
+   112    42x          $this->queue($this->receiving($id)?->stop($code));
+   113    42x          $this->flow();
    114             }
    115
+   116   327x      public function frame(object $frame): void
    117             {
+   118   327x          if ($frame instanceof Stream) {
+   119   307x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->data($frame) ?? 0);
+   120    90x          } elseif ($frame instanceof ResetStream) {
+   121    39x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->reset($frame) ?? 0);
+   122    58x          } elseif ($frame instanceof StopSending) {
+   123    13x              $stream = $this->streams->send($frame->streamId);
    124
+   125    13x              if ($stream instanceof SendStream) {
+   126    13x                  $this->stops[$frame->streamId] ??= $frame->errorCode;
+   127    13x                  $this->queue($stream->stopped($frame->errorCode));
    128                     }
+   129    46x          } elseif ($frame instanceof MaxData) {
+   130    10x              $this->streams->maxData($frame);
+   131    45x          } elseif ($frame instanceof MaxStreamData) {
+   132    13x              $this->streams->send($frame->streamId)?->credit($frame->maximum);
+   133    33x          } elseif ($frame instanceof MaxStreams) {
+   134     9x              $this->streams->maxStreams($frame);
+   135    29x          } elseif ($frame instanceof StreamDataBlocked) {
+   136     3x              $this->streams->receive($frame->streamId);
+   137    26x          } elseif ($frame instanceof NewConnectionId) {
+   138     3x              $this->queue(...$this->cids->add($frame));
+   139    23x          } elseif ($frame instanceof PathChallenge) {
+   140     3x              $this->queue(new PathResponse($frame->data));
    141                 }
    142             }
    143
+   144   304x      public function acked(object $frame): void
    145             {
+   146   304x          if ($frame instanceof Stream) {
+   147   289x              $this->streams->send($frame->streamId)?->acked($frame->offset, \strlen($frame->data), $frame->fin);
+   148    70x          } elseif ($frame instanceof ResetStream) {
+   149    33x              $this->streams->send($frame->streamId)?->resetAcknowledged();
+   150    67x          } elseif ($frame instanceof RetireConnectionId) {
+   151     3x              $this->cids->retirementAcked($frame->sequence);
    152                 }
    153             }
    154
+   155    32x      public function lost(object $frame): void
    156             {
+   157    32x          if ($frame instanceof Stream) {
+   158    20x              $this->streams->send($frame->streamId)?->lost($frame->offset, \strlen($frame->data), $frame->fin);
+   159    20x              $this->active[$frame->streamId] = true;
+   160    23x          } elseif ($frame instanceof MaxData || $frame instanceof MaxStreamData || $frame instanceof MaxStreams) {
+   161     5x              $this->queue($this->streams->current($frame));
+   162    18x          } elseif (!$frame instanceof Ack && !$frame instanceof PathResponse) {
+   163     8x              $this->queue($frame);
    164                 }
    165             }
    166
+   167   423x      public function nextStream(int $room): ?Stream
    168             {
+   169   423x          foreach (array_keys($this->active) as $id) {
+   170   303x              unset($this->active[$id]);
+   171   303x              $frame = $this->streams->send($id)?->next($room);
    172
+   173   303x              if ($frame instanceof Stream) {
+   174   302x                  $this->active[$id] = true;
    175
+   176   302x                  return $frame;
    177                     }
    178                 }
    179
+   180   423x          return null;
    181             }
    182
+   183   436x      public function flow(): void
    184             {
+   185   436x          foreach ([...$this->streams->updates(), ...$this->streams->blocked()] as $frame) {
+   186    41x              $this->queue($frame);
    187                 }
    188
+   189   436x          $this->forgetStops();
    190             }
    191
+   192   436x      private function forgetStops(): void
    193             {
+   194   436x          foreach (array_keys($this->stops) as $id) {
+   195    13x              if (!$this->streams->holds($id)) {
+   196     7x                  unset($this->stops[$id]);
    197                     }
    198                 }
    199             }
    200
+   201   307x      private function sending(int $id): ?SendStream
    202             {
    203                 try {
+   204   307x              if ($this->streams->known($id)) {
+   205   307x                  return $this->streams->send($id);
    206                     }
+   207     1x          } catch (ProtocolError) {
    208                 }
    209
+   210     2x          throw new LogicException(\sprintf('Stream %d is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.', $id));
    211             }
    212
+   213   309x      private function receiving(int $id): ?ReceiveStream
    214             {
    215                 try {
+   216   309x              return $this->streams->known($id) ? $this->streams->receive($id) : null;
+   217     1x          } catch (ProtocolError) {
+   218     1x              throw new LogicException(\sprintf('Stream %d is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.', $id));
    219                 }
    220             }
    221
+   222   315x      private function opened(?int $id): ?int
    223             {
+   224   315x          $this->flow();
    225
+   226   315x          return $id;
    227             }
    228
+   229    93x      private function queue(?object ...$frames): void
    230             {
+   231    93x          foreach ($frames as $frame) {
+   232    93x              if ($frame !== null) {
+   233    87x                  $this->space->queue($frame);
    234                     }
    235                 }
    236             }
    237         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
