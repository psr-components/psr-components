[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Assembler.php`

# `packages/http-client/src/Internal/Quic/Php/Assembler.php`

**100.0%** of lines covered: 83 of 83.

[View on GitHub](https://github.com/psr-components/psr-components/blob/02abb694690723993067f68e3ca1f7c0da219a86/packages/http-client/src/Internal/Quic/Php/Assembler.php) at `02abb69`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-26 | no change | 100.0% | [#99 fix\(http-client\): help a QUIC server recover a handshake whose packets are lost](https://github.com/psr-components/psr-components/pull/99) |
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
+    34   623x      public function __construct(private Recovery $recovery, private NewReno $cc, private int $ackDelayExponent, private int $maxAckDelayNs) {}
     35
     36             /**
     37              * @param list<PacketSpace> $spaces
     38              * @param Closure(int): ?Stream $streams
     39              */
+    40   622x      public function datagram(array $spaces, string $dcid, string $scid, string $token, int $now, Closure $streams): ?string
     41             {
+    42   622x          $open = $this->cc->canSend(self::MAX_DATAGRAM);
+    43   622x          $drafts = [];
+    44   622x          $room = self::MAX_DATAGRAM;
+    45   622x          $handshakeProbe = false;
     46
+    47   622x          foreach ($spaces as $space) {
+    48   622x              if (!$space->write() instanceof Keys || ($handshakeProbe && $space->space === Space::Application)) {
+    49   617x                  continue;
     50                     }
     51
+    52   622x              $probing = $space->probes > 0;
+    53   622x              $overhead = self::header($space->space, $dcid, $scid, $token) + self::MAX_PACKET_NUMBER_LENGTH + self::TAG_LENGTH;
+    54   622x              $draft = $this->draft($space, $room - $overhead, $open || $probing, $now, $streams);
     55
+    56   622x              if ($draft !== null) {
+    57   622x                  $drafts[] = $draft;
+    58   622x                  $room -= $overhead + \strlen($draft[2]);
+    59   622x                  $handshakeProbe = $probing && $space->space === Space::Handshake;
     60                     }
     61                 }
     62
+    63   622x          return $drafts === [] ? null : $this->seal($drafts, $dcid, $scid, $token, $now);
     64             }
     65
+    66   622x      public function due(PacketSpace $space): ?int
     67             {
+    68   622x          return $space->acks->due($this->delay($space));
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
+    81   622x      private function draft(PacketSpace $space, int $budget, bool $elicit, int $now, Closure $streams): ?array
     82             {
+    83   622x          $due = $this->due($space);
+    84   622x          $ack = $due === null && !$space->acks->unreported($now, $this->fresh($space)) ? null : $space->acks->frame($now, $this->ackDelayExponent);
+    85   622x          $payload = $ack instanceof Ack ? FrameCodec::encode($ack) : '';
     86
+    87   622x          if (\strlen($payload) > $budget) {
+    88     1x              $ack = null;
+    89     1x              $payload = '';
     90                 }
     91
+    92   622x          $frames = [];
     93
+    94   622x          while ($elicit && ($crypto = $space->nextCrypto($budget - \strlen($payload) - self::CRYPTO_FRAME_OVERHEAD)) instanceof Crypto) {
+    95   619x              $frames[] = $crypto;
+    96   619x              $payload .= FrameCodec::encode($crypto);
     97                 }
     98
+    99   622x          while ($elicit && ($control = $space->nextControl($budget - \strlen($payload))) !== null) {
+   100   115x              $frames[] = $control;
+   101   115x              $payload .= FrameCodec::encode($control);
    102                 }
    103
+   104   622x          while ($elicit && $space->space === Space::Application && ($room = $budget - \strlen($payload) - self::STREAM_FRAME_OVERHEAD) > 0 && ($stream = $streams($room)) instanceof Stream) {
+   105   386x              $frames[] = $stream;
+   106   386x              $payload .= FrameCodec::encode($stream);
    107                 }
    108
+   109   622x          $eliciting = $frames !== [];
+   110   622x          $answer = !$eliciting && $elicit && $due === null && $ack instanceof Ack && !$space->answered && $space->space !== Space::Application && $space->acks->unconfirmed();
    111
+   112   622x          if (!$eliciting && ($answer || $space->probes > 0 || ($elicit && $space->space === Space::Application && $ack instanceof Ack && $due !== null && $due <= $now && $space->ackOnly() >= self::MAX_ACK_ONLY))) {
+   113    36x              $payload .= self::PING;
+   114    36x              $eliciting = true;
    115                 }
    116
+   117   622x          if (!$eliciting && (!$ack instanceof Ack || $due === null || $due > $now)) {
+   118   613x              return null;
    119                 }
    120
+   121   622x          if ($ack instanceof Ack) {
+   122   547x              $frames[] = $ack;
+   123   547x              $space->ackSent($ack);
    124                 }
    125
+   126   622x          if ($answer) {
+   127     4x              $space->answered = true;
    128                 }
    129
+   130   622x          if ($eliciting && $space->probes > 0) {
+   131    92x              --$space->probes;
+   132    92x              $space->answered = false;
    133                 }
    134
+   135   622x          return [$space, $frames, $payload, $eliciting];
    136             }
    137
    138             /**
    139              * @param non-empty-list<array{PacketSpace, list<object>, string, bool}> $drafts
    140              */
+   141   623x      private function seal(array $drafts, string $dcid, string $scid, string $token, int $now): string
    142             {
+   143   623x          $padded = null;
    144
+   145   623x          if (array_any($drafts, static fn(array $draft): bool => $draft[0]->space === Space::Initial)) {
+   146   621x              $sizes = array_map(static fn(array $draft): int => \strlen($draft[2]), $drafts);
+   147   621x              $padded = array_keys($sizes, max($sizes), true)[0];
    148                 }
    149
+   150   623x          $sealed = [];
+   151   623x          $room = self::MAX_DATAGRAM;
    152
+   153   623x          foreach ($drafts as $index => [$space, $frames, $payload, $eliciting]) {
+   154   623x              if ($index !== $padded) {
+   155   564x                  $sealed[$index] = $this->packet($space, $frames, $payload, $eliciting, false, $dcid, $scid, $token, $now);
+   156   564x                  $room -= \strlen($sealed[$index]);
    157                     }
    158                 }
    159
+   160   623x          if ($padded !== null) {
+   161   621x              [$space, $frames, $payload, $eliciting] = $drafts[$padded];
+   162   621x              $sealed[$padded] = $this->packet($space, $frames, $payload, $eliciting, $room, $dcid, $scid, $token, $now);
    163                 }
    164
+   165   623x          ksort($sealed);
    166
+   167   623x          return implode('', $sealed);
    168             }
    169
    170             /**
    171              * @param list<object> $frames
    172              */
+   173   623x      private function packet(PacketSpace $space, array $frames, string $payload, bool $eliciting, int|false $size, string $dcid, string $scid, string $token, int $now): string
    174             {
+   175   623x          $number = $space->nextNumber();
+   176   623x          $type = match ($space->space) {
+   177   623x              Space::Initial => PacketType::Initial,
+   178   564x              Space::Handshake => PacketType::Handshake,
+   179   492x              Space::Application => PacketType::OneRtt,
    180                 };
+   181   623x          $token = $type === PacketType::Initial ? $token : '';
    182
+   183   623x          if ($size !== false) {
+   184   621x              $length = \strlen(PacketNumber::encode($number, $space->largestAcked()));
+   185   621x              $payload = str_pad($payload, $size - self::header($space->space, $dcid, $scid, $token) - $length - self::TAG_LENGTH, "\0");
    186                 }
    187
+   188   623x          $packet = Packets::seal($type, $dcid, $scid, $token, $number, $space->largestAcked(), $payload, $space->write() ?? throw new LogicException(sprintf('The %s space has no keys to seal a packet with; assemble packets only in spaces whose keys are installed.', $space->space->name)), $space->phase());
+   189   623x          $space->recordSent($number, $eliciting);
+   190   623x          $this->recovery->sent(new SentPacket($number, $space->space, $now, \strlen($packet), $eliciting, $eliciting || $size !== false, $frames));
    191
+   192   623x          return $packet;
    193             }
    194
+   195   622x      private function fresh(PacketSpace $space): int
    196             {
+   197   622x          return max($this->delay($space), Recovery::GRANULARITY);
    198             }
    199
+   200   622x      private function delay(PacketSpace $space): int
    201             {
+   202   622x          return $space->space === Space::Application ? $this->maxAckDelayNs : 0;
    203             }
    204
+   205   623x      private static function header(Space $space, string $dcid, string $scid, string $token): int
    206             {
    207                 return match ($space) {
+   208   623x              Space::Initial => 1 + 4 + 1 + \strlen($dcid) + 1 + \strlen($scid) + VarInt::length(\strlen($token)) + \strlen($token) + 2,
+   209   539x              Space::Handshake => 1 + 4 + 1 + \strlen($dcid) + 1 + \strlen($scid) + 2,
+   210   623x              Space::Application => 1 + \strlen($dcid),
    211                 };
    212             }
    213         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
