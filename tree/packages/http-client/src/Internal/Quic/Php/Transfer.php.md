[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Transfer.php`

# `packages/http-client/src/Internal/Quic/Php/Transfer.php`

**100.0%** of lines covered: 74 of 74.

[View on GitHub](https://github.com/psr-components/psr-components/blob/41f66074262d33cb4528052ed64af98d2387a96e/packages/http-client/src/Internal/Quic/Php/Transfer.php) at `41f6607`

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
+    34   452x      public function __construct(private readonly TransportParameters $local, private readonly PacketSpace $space, private readonly ConnectionIds $cids)
     35             {
+    36   452x          $this->streams = new Streams(Role::Client, $local, new TransportParameters());
     37             }
     38
+    39   399x      public function establish(TransportParameters $peer): void
     40             {
+    41   399x          $this->streams = new Streams(Role::Client, $this->local, $peer);
     42             }
     43
+    44   288x      public function openBidirectional(): ?int
     45             {
+    46   288x          return $this->opened($this->streams->openBidirectional());
     47             }
     48
+    49   233x      public function availableBidirectional(): int
     50             {
+    51   233x          return $this->streams->availableBidirectional();
     52             }
     53
+    54   234x      public function openUnidirectional(): ?int
     55             {
+    56   234x          return $this->opened($this->streams->openUnidirectional());
     57             }
     58
+    59   286x      public function write(int $id, string $bytes, bool $fin): int
     60             {
+    61   286x          $written = $this->sending($id)?->write($bytes, $fin) ?? 0;
+    62   284x          $this->active[$id] = true;
+    63   284x          $this->flow();
     64
+    65   284x          return $written;
     66             }
     67
+    68    14x      public function writable(int $id): int
     69             {
+    70    14x          return $this->sending($id)?->writable() ?? 0;
     71             }
     72
+    73   286x      public function read(int $id): string
     74             {
+    75   286x          $bytes = $this->receiving($id)?->read() ?? '';
+    76   285x          $this->flow();
     77
+    78   285x          return $bytes;
     79             }
     80
+    81   283x      public function finished(int $id): bool
     82             {
+    83   283x          return $this->streams->known($id) && ($this->receiving($id)?->finished() ?? true);
     84             }
     85
     86             /**
     87              * @return list<int>
     88              */
+    89   242x      public function incoming(): array
     90             {
+    91   242x          return $this->streams->incoming();
     92             }
     93
+    94   239x      public function resetReceived(int $id): ?int
     95             {
+    96   239x          return $this->receiving($id)?->resetCode();
     97             }
     98
+    99   235x      public function stopReceived(int $id): ?int
    100             {
+   101   235x          return $this->stops[$id] ?? null;
    102             }
    103
+   104    38x      public function reset(int $id, int $code): void
    105             {
+   106    38x          $this->queue($this->sending($id)?->reset($code));
+   107    38x          $this->flow();
    108             }
    109
+   110    41x      public function stop(int $id, int $code): void
    111             {
+   112    41x          $this->queue($this->receiving($id)?->stop($code));
+   113    41x          $this->flow();
    114             }
    115
+   116   308x      public function frame(object $frame): void
    117             {
+   118   308x          if ($frame instanceof Stream) {
+   119   289x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->data($frame) ?? 0);
+   120    81x          } elseif ($frame instanceof ResetStream) {
+   121    33x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->reset($frame) ?? 0);
+   122    53x          } elseif ($frame instanceof StopSending) {
+   123    11x              $stream = $this->streams->send($frame->streamId);
    124
+   125    11x              if ($stream instanceof SendStream) {
+   126    11x                  $this->stops[$frame->streamId] ??= $frame->errorCode;
+   127    11x                  $this->queue($stream->stopped($frame->errorCode));
    128                     }
+   129    42x          } elseif ($frame instanceof MaxData) {
+   130    10x              $this->streams->maxData($frame);
+   131    41x          } elseif ($frame instanceof MaxStreamData) {
+   132    12x              $this->streams->send($frame->streamId)?->credit($frame->maximum);
+   133    30x          } elseif ($frame instanceof MaxStreams) {
+   134     6x              $this->streams->maxStreams($frame);
+   135    29x          } elseif ($frame instanceof StreamDataBlocked) {
+   136     3x              $this->streams->receive($frame->streamId);
+   137    26x          } elseif ($frame instanceof NewConnectionId) {
+   138     3x              $this->queue(...$this->cids->add($frame));
+   139    23x          } elseif ($frame instanceof PathChallenge) {
+   140     3x              $this->queue(new PathResponse($frame->data));
    141                 }
    142             }
    143
+   144   277x      public function acked(object $frame): void
    145             {
+   146   277x          if ($frame instanceof Stream) {
+   147   269x              $this->streams->send($frame->streamId)?->acked($frame->offset, \strlen($frame->data), $frame->fin);
+   148    52x          } elseif ($frame instanceof RetireConnectionId) {
+   149     2x              $this->cids->retirementAcked($frame->sequence);
    150                 }
    151             }
    152
+   153    18x      public function lost(object $frame): void
    154             {
+   155    18x          if ($frame instanceof Stream) {
+   156     8x              $this->streams->send($frame->streamId)?->lost($frame->offset, \strlen($frame->data), $frame->fin);
+   157     8x              $this->active[$frame->streamId] = true;
+   158    16x          } elseif ($frame instanceof MaxData || $frame instanceof MaxStreamData || $frame instanceof MaxStreams) {
+   159     5x              $this->queue($this->streams->current($frame));
+   160    11x          } elseif (!$frame instanceof Ack && !$frame instanceof PathResponse) {
+   161     8x              $this->queue($frame);
    162                 }
    163             }
    164
+   165   395x      public function nextStream(int $room): ?Stream
    166             {
+   167   395x          foreach (array_keys($this->active) as $id) {
+   168   282x              unset($this->active[$id]);
+   169   282x              $frame = $this->streams->send($id)?->next($room);
    170
+   171   282x              if ($frame instanceof Stream) {
+   172   281x                  $this->active[$id] = true;
    173
+   174   281x                  return $frame;
    175                     }
    176                 }
    177
+   178   395x          return null;
    179             }
    180
+   181   407x      public function flow(): void
    182             {
+   183   407x          foreach ([...$this->streams->updates(), ...$this->streams->blocked()] as $frame) {
+   184    36x              $this->queue($frame);
    185                 }
    186             }
    187
+   188   286x      private function sending(int $id): ?SendStream
    189             {
    190                 try {
+   191   286x              if ($this->streams->known($id)) {
+   192   286x                  return $this->streams->send($id);
    193                     }
+   194     1x          } catch (ProtocolError) {
    195                 }
    196
+   197     2x          throw new LogicException(\sprintf('Stream %d is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.', $id));
    198             }
    199
+   200   291x      private function receiving(int $id): ?ReceiveStream
    201             {
    202                 try {
+   203   291x              return $this->streams->known($id) ? $this->streams->receive($id) : null;
+   204     1x          } catch (ProtocolError) {
+   205     1x              throw new LogicException(\sprintf('Stream %d is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.', $id));
    206                 }
    207             }
    208
+   209   294x      private function opened(?int $id): ?int
    210             {
+   211   294x          $this->flow();
    212
+   213   294x          return $id;
    214             }
    215
+   216    85x      private function queue(?object ...$frames): void
    217             {
+   218    85x          foreach ($frames as $frame) {
+   219    85x              if ($frame !== null) {
+   220    79x                  $this->space->queue($frame);
    221                     }
    222                 }
    223             }
    224         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
