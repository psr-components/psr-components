[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Assembler.php`

# `packages/http-client/src/Internal/Quic/Php/Assembler.php`

**100.0%** of lines covered: 78 of 78.

[View on GitHub](https://github.com/psr-components/psr-components/blob/5ff0aaf89540e8647b1a402976094ffea830cc80/packages/http-client/src/Internal/Quic/Php/Assembler.php) at `5ff0aaf`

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
+    34   612x      public function __construct(private Recovery $recovery, private NewReno $cc, private int $ackDelayExponent, private int $maxAckDelayNs) {}
     35
     36             /**
     37              * @param list<PacketSpace> $spaces
     38              * @param Closure(int): ?Stream $streams
     39              */
+    40   611x      public function datagram(array $spaces, string $dcid, string $scid, string $token, int $now, Closure $streams): ?string
     41             {
+    42   611x          $open = $this->cc->canSend(self::MAX_DATAGRAM);
+    43   611x          $drafts = [];
+    44   611x          $room = self::MAX_DATAGRAM;
+    45   611x          $handshakeProbe = false;
     46
+    47   611x          foreach ($spaces as $space) {
+    48   611x              if (!$space->write() instanceof Keys || ($handshakeProbe && $space->space === Space::Application)) {
+    49   610x                  continue;
     50                     }
     51
+    52   611x              $probing = $space->probes > 0;
+    53   611x              $overhead = self::header($space->space, $dcid, $scid, $token) + self::MAX_PACKET_NUMBER_LENGTH + self::TAG_LENGTH;
+    54   611x              $draft = $this->draft($space, $room - $overhead, $open || $probing, $now, $streams);
     55
+    56   611x              if ($draft !== null) {
+    57   611x                  $drafts[] = $draft;
+    58   611x                  $room -= $overhead + \strlen($draft[2]);
+    59   611x                  $handshakeProbe = $probing && $space->space === Space::Handshake;
     60                     }
     61                 }
     62
+    63   611x          return $drafts === [] ? null : $this->seal($drafts, $dcid, $scid, $token, $now);
     64             }
     65
+    66   611x      public function due(PacketSpace $space): ?int
     67             {
+    68   611x          return $space->acks->due($this->delay($space));
     69             }
     70
+    71   145x      public function close(PacketSpace $space, ConnectionClose $frame, string $dcid, string $scid, string $token, int $now): string
     72             {
+    73   145x          return $this->seal([[$space, [], FrameCodec::encode($frame), false]], $dcid, $scid, $token, $now);
     74             }
     75
     76             /**
     77              * @param Closure(int): ?Stream $streams
     78              *
     79              * @return array{PacketSpace, list<object>, string, bool}|null
     80              */
+    81   611x      private function draft(PacketSpace $space, int $budget, bool $elicit, int $now, Closure $streams): ?array
     82             {
+    83   611x          $due = $this->due($space);
+    84   611x          $ack = $due === null && !$space->acks->unreported($now, $this->delay($space)) ? null : $space->acks->frame($now, $this->ackDelayExponent);
+    85   611x          $payload = $ack instanceof Ack ? FrameCodec::encode($ack) : '';
     86
+    87   611x          if (\strlen($payload) > $budget) {
+    88     1x              $ack = null;
+    89     1x              $payload = '';
     90                 }
     91
+    92   611x          $frames = [];
     93
+    94   611x          while ($elicit && ($crypto = $space->nextCrypto($budget - \strlen($payload) - self::CRYPTO_FRAME_OVERHEAD)) instanceof Crypto) {
+    95   611x              $frames[] = $crypto;
+    96   611x              $payload .= FrameCodec::encode($crypto);
     97                 }
     98
+    99   611x          while ($elicit && ($control = $space->nextControl($budget - \strlen($payload))) !== null) {
+   100   115x              $frames[] = $control;
+   101   115x              $payload .= FrameCodec::encode($control);
    102                 }
    103
+   104   611x          while ($elicit && $space->space === Space::Application && ($room = $budget - \strlen($payload) - self::STREAM_FRAME_OVERHEAD) > 0 && ($stream = $streams($room)) instanceof Stream) {
+   105   386x              $frames[] = $stream;
+   106   386x              $payload .= FrameCodec::encode($stream);
    107                 }
    108
+   109   611x          $eliciting = $frames !== [];
    110
+   111   611x          if (!$eliciting && ($space->probes > 0 || ($elicit && $space->space === Space::Application && $ack instanceof Ack && $due !== null && $due <= $now && $space->ackOnly() >= self::MAX_ACK_ONLY))) {
+   112    29x              $payload .= self::PING;
+   113    29x              $eliciting = true;
    114                 }
    115
+   116   611x          if (!$eliciting && (!$ack instanceof Ack || $due === null || $due > $now)) {
+   117   602x              return null;
    118                 }
    119
+   120   611x          if ($ack instanceof Ack) {
+   121   536x              $frames[] = $ack;
+   122   536x              $space->ackSent($ack);
    123                 }
    124
+   125   611x          if ($eliciting && $space->probes > 0) {
+   126    85x              --$space->probes;
    127                 }
    128
+   129   611x          return [$space, $frames, $payload, $eliciting];
    130             }
    131
    132             /**
    133              * @param non-empty-list<array{PacketSpace, list<object>, string, bool}> $drafts
    134              */
+   135   612x      private function seal(array $drafts, string $dcid, string $scid, string $token, int $now): string
    136             {
+   137   612x          $padded = null;
    138
+   139   612x          if (array_any($drafts, static fn(array $draft): bool => $draft[0]->space === Space::Initial)) {
+   140   612x              $sizes = array_map(static fn(array $draft): int => \strlen($draft[2]), $drafts);
+   141   612x              $padded = array_keys($sizes, max($sizes), true)[0];
    142                 }
    143
+   144   612x          $sealed = [];
+   145   612x          $room = self::MAX_DATAGRAM;
    146
+   147   612x          foreach ($drafts as $index => [$space, $frames, $payload, $eliciting]) {
+   148   612x              if ($index !== $padded) {
+   149   558x                  $sealed[$index] = $this->packet($space, $frames, $payload, $eliciting, false, $dcid, $scid, $token, $now);
+   150   558x                  $room -= \strlen($sealed[$index]);
    151                     }
    152                 }
    153
+   154   612x          if ($padded !== null) {
+   155   612x              [$space, $frames, $payload, $eliciting] = $drafts[$padded];
+   156   612x              $sealed[$padded] = $this->packet($space, $frames, $payload, $eliciting, $room, $dcid, $scid, $token, $now);
    157                 }
    158
+   159   612x          ksort($sealed);
    160
+   161   612x          return implode('', $sealed);
    162             }
    163
    164             /**
    165              * @param list<object> $frames
    166              */
+   167   612x      private function packet(PacketSpace $space, array $frames, string $payload, bool $eliciting, int|false $size, string $dcid, string $scid, string $token, int $now): string
    168             {
+   169   612x          $number = $space->nextNumber();
+   170   612x          $type = match ($space->space) {
+   171   612x              Space::Initial => PacketType::Initial,
+   172   558x              Space::Handshake => PacketType::Handshake,
+   173   490x              Space::Application => PacketType::OneRtt,
    174                 };
+   175   612x          $token = $type === PacketType::Initial ? $token : '';
    176
+   177   612x          if ($size !== false) {
+   178   612x              $length = \strlen(PacketNumber::encode($number, $space->largestAcked()));
+   179   612x              $payload = str_pad($payload, $size - self::header($space->space, $dcid, $scid, $token) - $length - self::TAG_LENGTH, "\0");
    180                 }
    181
+   182   612x          $packet = Packets::seal($type, $dcid, $scid, $token, $number, $space->largestAcked(), $payload, $space->write() ?? throw new LogicException(sprintf('The %s space has no keys to seal a packet with; assemble packets only in spaces whose keys are installed.', $space->space->name)), $space->phase());
+   183   612x          $space->recordSent($number, $eliciting);
+   184   612x          $this->recovery->sent(new SentPacket($number, $space->space, $now, \strlen($packet), $eliciting, $eliciting || $size !== false, $frames));
    185
+   186   612x          return $packet;
    187             }
    188
+   189   611x      private function delay(PacketSpace $space): int
    190             {
+   191   611x          return $space->space === Space::Application ? $this->maxAckDelayNs : 0;
    192             }
    193
+   194   612x      private static function header(Space $space, string $dcid, string $scid, string $token): int
    195             {
    196                 return match ($space) {
+   197   612x              Space::Initial => 1 + 4 + 1 + \strlen($dcid) + 1 + \strlen($scid) + VarInt::length(\strlen($token)) + \strlen($token) + 2,
+   198   533x              Space::Handshake => 1 + 4 + 1 + \strlen($dcid) + 1 + \strlen($scid) + 2,
+   199   612x              Space::Application => 1 + \strlen($dcid),
    200                 };
    201             }
    202         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
