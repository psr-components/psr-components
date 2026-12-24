[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Assembler.php`

# `packages/http-client/src/Internal/Quic/Php/Assembler.php`

**100.0%** of lines covered: 78 of 78.

[View on GitHub](https://github.com/psr-components/psr-components/blob/1741e75528b90388986d737c699fc60afe1018ee/packages/http-client/src/Internal/Quic/Php/Assembler.php) at `1741e75`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-23 | no change | 100.0% | [#62 fix\(http-client\): tighten QUIC stream resets, probes and ACKs, and the TLS suite list](https://github.com/psr-components/psr-components/pull/62) |
| 2026-12-22 | no change | 100.0% | [#59 feat: run the PHP QUIC client in the QUIC Interop Runner](https://github.com/psr-components/psr-components/pull/59) |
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
      7         use Closure;
      8         use LogicException;
      9         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
     10         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
     11         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Crypto;
     12         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
     13         use PsrComponents\Http\Client\Internal\Quic\VarInt;
     14
     15         /**
     16          * @internal
     17          */
     18         final readonly class Assembler
     19         {
     20             public const int MAX_DATAGRAM = 1_200;
     21
     22             private const int TAG_LENGTH = 16;
     23
     24             private const int MAX_PACKET_NUMBER_LENGTH = 4;
     25
     26             private const int CRYPTO_FRAME_OVERHEAD = 11;
     27
     28             private const int STREAM_FRAME_OVERHEAD = 19;
     29
     30             private const string PING = "\x01";
     31
     32             private const int MAX_ACK_ONLY = 16;
     33
+    34   542x      public function __construct(private Recovery $recovery, private NewReno $cc, private int $ackDelayExponent, private int $maxAckDelayNs) {}
     35
     36             /**
     37              * @param list<PacketSpace> $spaces
     38              * @param Closure(int): ?Stream $streams
     39              */
+    40   541x      public function datagram(array $spaces, string $dcid, string $scid, string $token, int $now, Closure $streams): ?string
     41             {
+    42   541x          $open = $this->cc->canSend(self::MAX_DATAGRAM);
+    43   541x          $drafts = [];
+    44   541x          $room = self::MAX_DATAGRAM;
+    45   541x          $handshakeProbe = false;
     46
+    47   541x          foreach ($spaces as $space) {
+    48   541x              if (!$space->write() instanceof Keys || ($handshakeProbe && $space->space === Space::Application)) {
+    49   540x                  continue;
     50                     }
     51
+    52   541x              $probing = $space->probes > 0;
+    53   541x              $overhead = self::header($space->space, $dcid, $scid, $token) + self::MAX_PACKET_NUMBER_LENGTH + self::TAG_LENGTH;
+    54   541x              $draft = $this->draft($space, $room - $overhead, $open || $probing, $now, $streams);
     55
+    56   541x              if ($draft !== null) {
+    57   541x                  $drafts[] = $draft;
+    58   541x                  $room -= $overhead + \strlen($draft[2]);
+    59   541x                  $handshakeProbe = $probing && $space->space === Space::Handshake;
     60                     }
     61                 }
     62
+    63   541x          return $drafts === [] ? null : $this->seal($drafts, $dcid, $scid, $token, $now);
     64             }
     65
+    66   541x      public function due(PacketSpace $space): ?int
     67             {
+    68   541x          return $space->acks->due($this->delay($space));
     69             }
     70
+    71   126x      public function close(PacketSpace $space, ConnectionClose $frame, string $dcid, string $scid, string $token, int $now): string
     72             {
+    73   126x          return $this->seal([[$space, [], FrameCodec::encode($frame), false]], $dcid, $scid, $token, $now);
     74             }
     75
     76             /**
     77              * @param Closure(int): ?Stream $streams
     78              *
     79              * @return array{PacketSpace, list<object>, string, bool}|null
     80              */
+    81   541x      private function draft(PacketSpace $space, int $budget, bool $elicit, int $now, Closure $streams): ?array
     82             {
+    83   541x          $due = $this->due($space);
+    84   541x          $ack = $due === null && !$space->acks->unreported($now, $this->delay($space)) ? null : $space->acks->frame($now, $this->ackDelayExponent);
+    85   541x          $payload = $ack instanceof Ack ? FrameCodec::encode($ack) : '';
     86
+    87   541x          if (\strlen($payload) > $budget) {
+    88     1x              $ack = null;
+    89     1x              $payload = '';
     90                 }
     91
+    92   541x          $frames = [];
     93
+    94   541x          while ($elicit && ($crypto = $space->nextCrypto($budget - \strlen($payload) - self::CRYPTO_FRAME_OVERHEAD)) instanceof Crypto) {
+    95   541x              $frames[] = $crypto;
+    96   541x              $payload .= FrameCodec::encode($crypto);
     97                 }
     98
+    99   541x          while ($elicit && ($control = $space->nextControl($budget - \strlen($payload))) !== null) {
+   100   108x              $frames[] = $control;
+   101   108x              $payload .= FrameCodec::encode($control);
    102                 }
    103
+   104   541x          while ($elicit && $space->space === Space::Application && ($room = $budget - \strlen($payload) - self::STREAM_FRAME_OVERHEAD) > 0 && ($stream = $streams($room)) instanceof Stream) {
+   105   339x              $frames[] = $stream;
+   106   339x              $payload .= FrameCodec::encode($stream);
    107                 }
    108
+   109   541x          $eliciting = $frames !== [];
    110
+   111   541x          if (!$eliciting && ($space->probes > 0 || ($elicit && $space->space === Space::Application && $ack instanceof Ack && $due !== null && $due <= $now && $space->ackOnly() >= self::MAX_ACK_ONLY))) {
+   112    23x              $payload .= self::PING;
+   113    23x              $eliciting = true;
    114                 }
    115
+   116   541x          if (!$eliciting && (!$ack instanceof Ack || $due === null || $due > $now)) {
+   117   533x              return null;
    118                 }
    119
+   120   541x          if ($ack instanceof Ack) {
+   121   474x              $frames[] = $ack;
+   122   474x              $space->ackSent($ack);
    123                 }
    124
+   125   541x          if ($eliciting && $space->probes > 0) {
+   126    73x              --$space->probes;
    127                 }
    128
+   129   541x          return [$space, $frames, $payload, $eliciting];
    130             }
    131
    132             /**
    133              * @param non-empty-list<array{PacketSpace, list<object>, string, bool}> $drafts
    134              */
+   135   542x      private function seal(array $drafts, string $dcid, string $scid, string $token, int $now): string
    136             {
+   137   542x          $padded = null;
    138
+   139   542x          if (array_any($drafts, static fn(array $draft): bool => $draft[0]->space === Space::Initial)) {
+   140   542x              $sizes = array_map(static fn(array $draft): int => \strlen($draft[2]), $drafts);
+   141   542x              $padded = array_keys($sizes, max($sizes), true)[0];
    142                 }
    143
+   144   542x          $sealed = [];
+   145   542x          $room = self::MAX_DATAGRAM;
    146
+   147   542x          foreach ($drafts as $index => [$space, $frames, $payload, $eliciting]) {
+   148   542x              if ($index !== $padded) {
+   149   497x                  $sealed[$index] = $this->packet($space, $frames, $payload, $eliciting, false, $dcid, $scid, $token, $now);
+   150   497x                  $room -= \strlen($sealed[$index]);
    151                     }
    152                 }
    153
+   154   542x          if ($padded !== null) {
+   155   542x              [$space, $frames, $payload, $eliciting] = $drafts[$padded];
+   156   542x              $sealed[$padded] = $this->packet($space, $frames, $payload, $eliciting, $room, $dcid, $scid, $token, $now);
    157                 }
    158
+   159   542x          ksort($sealed);
    160
+   161   542x          return implode('', $sealed);
    162             }
    163
    164             /**
    165              * @param list<object> $frames
    166              */
+   167   542x      private function packet(PacketSpace $space, array $frames, string $payload, bool $eliciting, int|false $size, string $dcid, string $scid, string $token, int $now): string
    168             {
+   169   542x          $number = $space->nextNumber();
+   170   542x          $type = match ($space->space) {
+   171   542x              Space::Initial => PacketType::Initial,
+   172   497x              Space::Handshake => PacketType::Handshake,
+   173   436x              Space::Application => PacketType::OneRtt,
    174                 };
+   175   542x          $token = $type === PacketType::Initial ? $token : '';
    176
+   177   542x          if ($size !== false) {
+   178   542x              $length = \strlen(PacketNumber::encode($number, $space->largestAcked()));
+   179   542x              $payload = str_pad($payload, $size - self::header($space->space, $dcid, $scid, $token) - $length - self::TAG_LENGTH, "\0");
    180                 }
    181
+   182   542x          $packet = Packets::seal($type, $dcid, $scid, $token, $number, $space->largestAcked(), $payload, $space->write() ?? throw new LogicException(sprintf('The %s space has no keys to seal a packet with; assemble packets only in spaces whose keys are installed.', $space->space->name)), $space->phase());
+   183   542x          $space->recordSent($number, $eliciting);
+   184   542x          $this->recovery->sent(new SentPacket($number, $space->space, $now, \strlen($packet), $eliciting, $eliciting || $size !== false, $frames));
    185
+   186   542x          return $packet;
    187             }
    188
+   189   541x      private function delay(PacketSpace $space): int
    190             {
+   191   541x          return $space->space === Space::Application ? $this->maxAckDelayNs : 0;
    192             }
    193
+   194   542x      private static function header(Space $space, string $dcid, string $scid, string $token): int
    195             {
    196                 return match ($space) {
+   197   542x              Space::Initial => 1 + 4 + 1 + \strlen($dcid) + 1 + \strlen($scid) + VarInt::length(\strlen($token)) + \strlen($token) + 2,
+   198   473x              Space::Handshake => 1 + 4 + 1 + \strlen($dcid) + 1 + \strlen($scid) + 2,
+   199   542x              Space::Application => 1 + \strlen($dcid),
    200                 };
    201             }
    202         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
