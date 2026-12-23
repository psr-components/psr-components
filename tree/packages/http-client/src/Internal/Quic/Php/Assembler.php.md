[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Assembler.php`

# `packages/http-client/src/Internal/Quic/Php/Assembler.php`

**100.0%** of lines covered: 79 of 79.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4a5ccf33526c5fcd42569773039d4b91c673ebe/packages/http-client/src/Internal/Quic/Php/Assembler.php) at `b4a5ccf`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    34   484x      public function __construct(private Recovery $recovery, private NewReno $cc, private int $ackDelayExponent, private int $maxAckDelayNs) {}
     35
     36             /**
     37              * @param list<PacketSpace> $spaces
     38              * @param Closure(int): ?Stream $streams
     39              */
+    40   483x      public function datagram(array $spaces, string $dcid, string $scid, string $token, int $now, Closure $streams): ?string
     41             {
+    42   483x          $open = $this->cc->canSend(self::MAX_DATAGRAM);
+    43   483x          $drafts = [];
+    44   483x          $room = self::MAX_DATAGRAM;
+    45   483x          $handshakeProbe = false;
     46
+    47   483x          foreach ($spaces as $space) {
+    48   483x              if (!$space->write() instanceof Keys || ($handshakeProbe && $space->space === Space::Application)) {
+    49   482x                  continue;
     50                     }
     51
+    52   483x              $probing = $space->probes > 0;
+    53   483x              $overhead = self::header($space->space, $dcid, $scid, $token) + self::MAX_PACKET_NUMBER_LENGTH + self::TAG_LENGTH;
+    54   483x              $draft = $this->draft($space, $room - $overhead, $open || $probing, $now, $streams);
     55
+    56   483x              if ($draft !== null) {
+    57   483x                  $drafts[] = $draft;
+    58   483x                  $room -= $overhead + \strlen($draft[2]);
+    59   483x                  $handshakeProbe = $probing && $space->space === Space::Handshake;
     60                     }
     61                 }
     62
+    63   483x          return $drafts === [] ? null : $this->seal($drafts, $dcid, $scid, $token, $now);
     64             }
     65
+    66   483x      public function due(PacketSpace $space): ?int
     67             {
+    68   483x          return $space->acks->due($space->space === Space::Application ? $this->maxAckDelayNs : 0);
     69             }
     70
+    71   101x      public function close(PacketSpace $space, ConnectionClose $frame, string $dcid, string $scid, string $token, int $now): string
     72             {
+    73   101x          return $this->seal([[$space, [], FrameCodec::encode($frame), false]], $dcid, $scid, $token, $now);
     74             }
     75
     76             /**
     77              * @param Closure(int): ?Stream $streams
     78              *
     79              * @return array{PacketSpace, list<object>, string, bool}|null
     80              */
+    81   483x      private function draft(PacketSpace $space, int $budget, bool $elicit, int $now, Closure $streams): ?array
     82             {
+    83   483x          $due = $this->due($space);
+    84   483x          $ack = $due === null && !$space->acks->unreported() ? null : $space->acks->frame($now, $this->ackDelayExponent);
+    85   483x          $payload = $ack instanceof Ack ? FrameCodec::encode($ack) : '';
     86
+    87   483x          if (\strlen($payload) > $budget) {
+    88     1x              $ack = null;
+    89     1x              $payload = '';
     90                 }
     91
+    92   483x          $frames = [];
     93
+    94   483x          if ($space->probes > 0) {
+    95    54x              $space->resendCrypto();
     96                 }
     97
+    98   483x          while ($elicit && ($crypto = $space->nextCrypto($budget - \strlen($payload) - self::CRYPTO_FRAME_OVERHEAD)) instanceof Crypto) {
+    99   483x              $frames[] = $crypto;
+   100   483x              $payload .= FrameCodec::encode($crypto);
    101                 }
    102
+   103   483x          while ($elicit && ($control = $space->nextControl($budget - \strlen($payload))) !== null) {
+   104    87x              $frames[] = $control;
+   105    87x              $payload .= FrameCodec::encode($control);
    106                 }
    107
+   108   483x          while ($elicit && $space->space === Space::Application && ($room = $budget - \strlen($payload) - self::STREAM_FRAME_OVERHEAD) > 0 && ($stream = $streams($room)) instanceof Stream) {
+   109   302x              $frames[] = $stream;
+   110   302x              $payload .= FrameCodec::encode($stream);
    111                 }
    112
+   113   483x          $eliciting = $frames !== [];
    114
+   115   483x          if (!$eliciting && ($space->probes > 0 || ($elicit && $space->space === Space::Application && $ack instanceof Ack && $due !== null && $due <= $now && $space->ackOnly() >= self::MAX_ACK_ONLY))) {
+   116    12x              $payload .= self::PING;
+   117    12x              $eliciting = true;
    118                 }
    119
+   120   483x          if (!$eliciting && (!$ack instanceof Ack || $due === null || $due > $now)) {
+   121   475x              return null;
    122                 }
    123
+   124   483x          if ($ack instanceof Ack) {
+   125   428x              $frames[] = $ack;
+   126   428x              $space->ackSent($ack);
    127                 }
    128
+   129   483x          if ($eliciting && $space->probes > 0) {
+   130    54x              --$space->probes;
    131                 }
    132
+   133   483x          return [$space, $frames, $payload, $eliciting];
    134             }
    135
    136             /**
    137              * @param non-empty-list<array{PacketSpace, list<object>, string, bool}> $drafts
    138              */
+   139   484x      private function seal(array $drafts, string $dcid, string $scid, string $token, int $now): string
    140             {
+   141   484x          $padded = null;
    142
+   143   484x          if (array_any($drafts, static fn(array $draft): bool => $draft[0]->space === Space::Initial)) {
+   144   484x              $sizes = array_map(static fn(array $draft): int => \strlen($draft[2]), $drafts);
+   145   484x              $padded = array_keys($sizes, max($sizes), true)[0];
    146                 }
    147
+   148   484x          $sealed = [];
+   149   484x          $room = self::MAX_DATAGRAM;
    150
+   151   484x          foreach ($drafts as $index => [$space, $frames, $payload, $eliciting]) {
+   152   484x              if ($index !== $padded) {
+   153   448x                  $sealed[$index] = $this->packet($space, $frames, $payload, $eliciting, false, $dcid, $scid, $token, $now);
+   154   448x                  $room -= \strlen($sealed[$index]);
    155                     }
    156                 }
    157
+   158   484x          if ($padded !== null) {
+   159   484x              [$space, $frames, $payload, $eliciting] = $drafts[$padded];
+   160   484x              $sealed[$padded] = $this->packet($space, $frames, $payload, $eliciting, $room, $dcid, $scid, $token, $now);
    161                 }
    162
+   163   484x          ksort($sealed);
    164
+   165   484x          return implode('', $sealed);
    166             }
    167
    168             /**
    169              * @param list<object> $frames
    170              */
+   171   484x      private function packet(PacketSpace $space, array $frames, string $payload, bool $eliciting, int|false $size, string $dcid, string $scid, string $token, int $now): string
    172             {
+   173   484x          $number = $space->nextNumber();
+   174   484x          $type = match ($space->space) {
+   175   484x              Space::Initial => PacketType::Initial,
+   176   448x              Space::Handshake => PacketType::Handshake,
+   177   392x              Space::Application => PacketType::OneRtt,
    178                 };
+   179   484x          $token = $type === PacketType::Initial ? $token : '';
    180
+   181   484x          if ($size !== false) {
+   182   484x              $length = \strlen(PacketNumber::encode($number, $space->largestAcked()));
+   183   484x              $payload = str_pad($payload, $size - self::header($space->space, $dcid, $scid, $token) - $length - self::TAG_LENGTH, "\0");
    184                 }
    185
+   186   484x          $packet = Packets::seal($type, $dcid, $scid, $token, $number, $space->largestAcked(), $payload, $space->write() ?? throw new LogicException(sprintf('The %s space has no keys to seal a packet with; assemble packets only in spaces whose keys are installed.', $space->space->name)), $space->phase());
+   187   484x          $space->recordSent($number, $eliciting);
+   188   484x          $this->recovery->sent(new SentPacket($number, $space->space, $now, \strlen($packet), $eliciting, $eliciting || $size !== false, $frames));
    189
+   190   484x          return $packet;
    191             }
    192
+   193   484x      private static function header(Space $space, string $dcid, string $scid, string $token): int
    194             {
    195                 return match ($space) {
+   196   484x              Space::Initial => 1 + 4 + 1 + \strlen($dcid) + 1 + \strlen($scid) + VarInt::length(\strlen($token)) + \strlen($token) + 2,
+   197   427x              Space::Handshake => 1 + 4 + 1 + \strlen($dcid) + 1 + \strlen($scid) + 2,
+   198   484x              Space::Application => 1 + \strlen($dcid),
    199                 };
    200             }
    201         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
