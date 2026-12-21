[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Transfer.php`

# `packages/http-client/src/Internal/Quic/Php/Transfer.php`

**100.0%** of lines covered: 73 of 73.

[View on GitHub](https://github.com/psr-components/psr-components/blob/999cced9e4574403523e93006c90cf758bb79ce6/packages/http-client/src/Internal/Quic/Php/Transfer.php) at `999cced`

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
+    34   155x      public function __construct(private readonly TransportParameters $local, private readonly PacketSpace $space, private readonly ConnectionIds $cids)
     35             {
+    36   155x          $this->streams = new Streams(Role::Client, $local, new TransportParameters());
     37             }
     38
+    39   135x      public function establish(TransportParameters $peer): void
     40             {
+    41   135x          $this->streams = new Streams(Role::Client, $this->local, $peer);
     42             }
     43
+    44    42x      public function openBidirectional(): ?int
     45             {
+    46    42x          return $this->opened($this->streams->openBidirectional());
     47             }
     48
+    49     4x      public function openUnidirectional(): ?int
     50             {
+    51     4x          return $this->opened($this->streams->openUnidirectional());
     52             }
     53
+    54    39x      public function write(int $id, string $bytes, bool $fin): int
     55             {
+    56    39x          $written = $this->sending($id)?->write($bytes, $fin) ?? 0;
+    57    37x          $this->active[$id] = true;
+    58    37x          $this->flow();
     59
+    60    37x          return $written;
     61             }
     62
+    63     4x      public function writable(int $id): int
     64             {
+    65     4x          return $this->sending($id)?->writable() ?? 0;
     66             }
     67
+    68    40x      public function read(int $id): string
     69             {
+    70    40x          $bytes = $this->receiving($id)?->read() ?? '';
+    71    39x          $this->flow();
     72
+    73    39x          return $bytes;
     74             }
     75
+    76    39x      public function finished(int $id): bool
     77             {
+    78    39x          return $this->streams->known($id) && ($this->receiving($id)?->finished() ?? true);
     79             }
     80
     81             /**
     82              * @return list<int>
     83              */
+    84     8x      public function incoming(): array
     85             {
+    86     8x          return $this->streams->incoming();
     87             }
     88
+    89     7x      public function resetReceived(int $id): ?int
     90             {
+    91     7x          return $this->receiving($id)?->resetCode();
     92             }
     93
+    94     4x      public function stopReceived(int $id): ?int
     95             {
+    96     4x          return $this->stops[$id] ?? null;
     97             }
     98
+    99     3x      public function reset(int $id, int $code): void
    100             {
+   101     3x          $this->queue($this->sending($id)?->reset($code));
+   102     3x          $this->flow();
    103             }
    104
+   105     3x      public function stop(int $id, int $code): void
    106             {
+   107     3x          $this->queue($this->receiving($id)?->stop($code));
+   108     3x          $this->flow();
    109             }
    110
+   111    62x      public function frame(object $frame): void
    112             {
+   113    62x          if ($frame instanceof Stream) {
+   114    44x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->data($frame) ?? 0);
+   115    38x          } elseif ($frame instanceof ResetStream) {
+   116     2x              $this->streams->connectionData($this->streams->receive($frame->streamId)?->reset($frame) ?? 0);
+   117    37x          } elseif ($frame instanceof StopSending) {
+   118     2x              $stream = $this->streams->send($frame->streamId);
    119
+   120     2x              if ($stream instanceof SendStream) {
+   121     2x                  $this->stops[$frame->streamId] ??= $frame->errorCode;
+   122     2x                  $this->queue($stream->stopped($frame->errorCode));
    123                     }
+   124    35x          } elseif ($frame instanceof MaxData) {
+   125     8x              $this->streams->maxData($frame);
+   126    34x          } elseif ($frame instanceof MaxStreamData) {
+   127    10x              $this->streams->send($frame->streamId)?->credit($frame->maximum);
+   128    24x          } elseif ($frame instanceof MaxStreams) {
+   129     1x              $this->streams->maxStreams($frame);
+   130    24x          } elseif ($frame instanceof StreamDataBlocked) {
+   131     2x              $this->streams->receive($frame->streamId);
+   132    22x          } elseif ($frame instanceof NewConnectionId) {
+   133     3x              $this->queue(...$this->cids->add($frame));
+   134    19x          } elseif ($frame instanceof PathChallenge) {
+   135     3x              $this->queue(new PathResponse($frame->data));
    136                 }
    137             }
    138
+   139    32x      public function acked(object $frame): void
    140             {
+   141    32x          if ($frame instanceof Stream) {
+   142    24x              $this->streams->send($frame->streamId)?->acked($frame->offset, \strlen($frame->data), $frame->fin);
+   143    20x          } elseif ($frame instanceof RetireConnectionId) {
+   144     2x              $this->cids->retirementAcked($frame->sequence);
    145                 }
    146             }
    147
+   148    16x      public function lost(object $frame): void
    149             {
+   150    16x          if ($frame instanceof Stream) {
+   151     7x              $this->streams->send($frame->streamId)?->lost($frame->offset, \strlen($frame->data), $frame->fin);
+   152     7x              $this->active[$frame->streamId] = true;
+   153    15x          } elseif ($frame instanceof MaxData || $frame instanceof MaxStreamData || $frame instanceof MaxStreams) {
+   154     5x              $this->queue($this->streams->current($frame));
+   155    10x          } elseif (!$frame instanceof Ack && !$frame instanceof PathResponse) {
+   156     7x              $this->queue($frame);
    157                 }
    158             }
    159
+   160   132x      public function nextStream(int $room): ?Stream
    161             {
+   162   132x          foreach (array_keys($this->active) as $id) {
+   163    35x              unset($this->active[$id]);
+   164    35x              $frame = $this->streams->send($id)?->next($room);
    165
+   166    35x              if ($frame instanceof Stream) {
+   167    34x                  $this->active[$id] = true;
    168
+   169    34x                  return $frame;
    170                     }
    171                 }
    172
+   173   132x          return null;
    174             }
    175
+   176   137x      public function flow(): void
    177             {
+   178   137x          foreach ([...$this->streams->updates(), ...$this->streams->blocked()] as $frame) {
+   179    24x              $this->queue($frame);
    180                 }
    181             }
    182
+   183    39x      private function sending(int $id): ?SendStream
    184             {
    185                 try {
+   186    39x              if ($this->streams->known($id)) {
+   187    39x                  return $this->streams->send($id);
    188                     }
+   189     1x          } catch (ProtocolError) {
    190                 }
    191
+   192     2x          throw new LogicException(\sprintf('Stream %d is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.', $id));
    193             }
    194
+   195    43x      private function receiving(int $id): ?ReceiveStream
    196             {
    197                 try {
+   198    43x              return $this->streams->known($id) ? $this->streams->receive($id) : null;
+   199     1x          } catch (ProtocolError) {
+   200     1x              throw new LogicException(\sprintf('Stream %d is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.', $id));
    201                 }
    202             }
    203
+   204    46x      private function opened(?int $id): ?int
    205             {
+   206    46x          $this->flow();
    207
+   208    46x          return $id;
    209             }
    210
+   211    35x      private function queue(?object ...$frames): void
    212             {
+   213    35x          foreach ($frames as $frame) {
+   214    35x              if ($frame !== null) {
+   215    35x                  $this->space->queue($frame);
    216                     }
    217                 }
    218             }
    219         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
