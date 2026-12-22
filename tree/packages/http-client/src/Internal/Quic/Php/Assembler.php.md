[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Assembler.php`

# `packages/http-client/src/Internal/Quic/Php/Assembler.php`

**100.0%** of lines covered: 74 of 74.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/Quic/Php/Assembler.php) at `9babd60`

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
+    34   448x      public function __construct(private Recovery $recovery, private NewReno $cc, private int $ackDelayExponent, private int $maxAckDelayNs) {}
     35
     36             /**
     37              * @param list<PacketSpace> $spaces
     38              * @param Closure(int): ?Stream $streams
     39              */
+    40   447x      public function datagram(array $spaces, string $dcid, string $scid, string $token, int $now, Closure $streams): ?string
     41             {
+    42   447x          $open = $this->cc->canSend(self::MAX_DATAGRAM);
+    43   447x          $drafts = [];
+    44   447x          $room = self::MAX_DATAGRAM;
     45
+    46   447x          foreach ($spaces as $space) {
+    47   447x              if (!$space->write() instanceof Keys) {
+    48   446x                  continue;
     49                     }
     50
+    51   447x              $overhead = self::header($space->space, $dcid, $scid, $token) + self::MAX_PACKET_NUMBER_LENGTH + self::TAG_LENGTH;
+    52   447x              $draft = $this->draft($space, $room - $overhead, $open || $space->probes > 0, $now, $streams);
     53
+    54   447x              if ($draft !== null) {
+    55   447x                  $drafts[] = $draft;
+    56   447x                  $room -= $overhead + \strlen($draft[2]);
     57                     }
     58                 }
     59
+    60   447x          return $drafts === [] ? null : $this->seal($drafts, $dcid, $scid, $token, $now);
     61             }
     62
+    63   447x      public function due(PacketSpace $space): ?int
     64             {
+    65   447x          return $space->acks->due($space->space === Space::Application ? $this->maxAckDelayNs : 0);
     66             }
     67
+    68    89x      public function close(PacketSpace $space, ConnectionClose $frame, string $dcid, string $scid, string $token, int $now): string
     69             {
+    70    89x          return $this->seal([[$space, [], FrameCodec::encode($frame), false]], $dcid, $scid, $token, $now);
     71             }
     72
     73             /**
     74              * @param Closure(int): ?Stream $streams
     75              *
     76              * @return array{PacketSpace, list<object>, string, bool}|null
     77              */
+    78   447x      private function draft(PacketSpace $space, int $budget, bool $elicit, int $now, Closure $streams): ?array
     79             {
+    80   447x          $due = $this->due($space);
+    81   447x          $ack = $due === null ? null : $space->acks->frame($now, $this->ackDelayExponent);
+    82   447x          $payload = $ack instanceof Ack ? FrameCodec::encode($ack) : '';
     83
+    84   447x          if (\strlen($payload) > $budget) {
+    85     1x              $ack = null;
+    86     1x              $payload = '';
     87                 }
     88
+    89   447x          $frames = [];
     90
+    91   447x          while ($elicit && ($crypto = $space->nextCrypto($budget - \strlen($payload) - self::CRYPTO_FRAME_OVERHEAD)) instanceof Crypto) {
+    92   447x              $frames[] = $crypto;
+    93   447x              $payload .= FrameCodec::encode($crypto);
     94                 }
     95
+    96   447x          while ($elicit && ($control = $space->nextControl($budget - \strlen($payload))) !== null) {
+    97    79x              $frames[] = $control;
+    98    79x              $payload .= FrameCodec::encode($control);
     99                 }
    100
+   101   447x          while ($elicit && $space->space === Space::Application && ($room = $budget - \strlen($payload) - self::STREAM_FRAME_OVERHEAD) > 0 && ($stream = $streams($room)) instanceof Stream) {
+   102   276x              $frames[] = $stream;
+   103   276x              $payload .= FrameCodec::encode($stream);
    104                 }
    105
+   106   447x          $eliciting = $frames !== [];
    107
+   108   447x          if (!$eliciting && ($space->probes > 0 || ($elicit && $space->space === Space::Application && $ack instanceof Ack && $due <= $now && $space->ackOnly() >= self::MAX_ACK_ONLY))) {
+   109    46x              $payload .= self::PING;
+   110    46x              $eliciting = true;
    111                 }
    112
+   113   447x          if (!$eliciting && (!$ack instanceof Ack || $due > $now)) {
+   114   441x              return null;
    115                 }
    116
+   117   447x          if ($ack instanceof Ack) {
+   118   394x              $frames[] = $ack;
+   119   394x              $space->ackSent($ack);
    120                 }
    121
+   122   447x          if ($eliciting && $space->probes > 0) {
+   123    44x              --$space->probes;
    124                 }
    125
+   126   447x          return [$space, $frames, $payload, $eliciting];
    127             }
    128
    129             /**
    130              * @param non-empty-list<array{PacketSpace, list<object>, string, bool}> $drafts
    131              */
+   132   448x      private function seal(array $drafts, string $dcid, string $scid, string $token, int $now): string
    133             {
+   134   448x          $padded = null;
    135
+   136   448x          if (array_any($drafts, static fn(array $draft): bool => $draft[0]->space === Space::Initial)) {
+   137   448x              $sizes = array_map(static fn(array $draft): int => \strlen($draft[2]), $drafts);
+   138   448x              $padded = array_keys($sizes, max($sizes), true)[0];
    139                 }
    140
+   141   448x          $sealed = [];
+   142   448x          $room = self::MAX_DATAGRAM;
    143
+   144   448x          foreach ($drafts as $index => [$space, $frames, $payload, $eliciting]) {
+   145   448x              if ($index !== $padded) {
+   146   415x                  $sealed[$index] = $this->packet($space, $frames, $payload, $eliciting, false, $dcid, $scid, $token, $now);
+   147   415x                  $room -= \strlen($sealed[$index]);
    148                     }
    149                 }
    150
+   151   448x          if ($padded !== null) {
+   152   448x              [$space, $frames, $payload, $eliciting] = $drafts[$padded];
+   153   448x              $sealed[$padded] = $this->packet($space, $frames, $payload, $eliciting, $room, $dcid, $scid, $token, $now);
    154                 }
    155
+   156   448x          ksort($sealed);
    157
+   158   448x          return implode('', $sealed);
    159             }
    160
    161             /**
    162              * @param list<object> $frames
    163              */
+   164   448x      private function packet(PacketSpace $space, array $frames, string $payload, bool $eliciting, int|false $size, string $dcid, string $scid, string $token, int $now): string
    165             {
+   166   448x          $number = $space->nextNumber();
+   167   448x          $type = match ($space->space) {
+   168   448x              Space::Initial => PacketType::Initial,
+   169   415x              Space::Handshake => PacketType::Handshake,
+   170   364x              Space::Application => PacketType::OneRtt,
    171                 };
+   172   448x          $token = $type === PacketType::Initial ? $token : '';
    173
+   174   448x          if ($size !== false) {
+   175   448x              $length = \strlen(PacketNumber::encode($number, $space->largestAcked()));
+   176   448x              $payload = str_pad($payload, $size - self::header($space->space, $dcid, $scid, $token) - $length - self::TAG_LENGTH, "\0");
    177                 }
    178
+   179   448x          $packet = Packets::seal($type, $dcid, $scid, $token, $number, $space->largestAcked(), $payload, $space->write() ?? throw new LogicException(sprintf('The %s space has no keys to seal a packet with; assemble packets only in spaces whose keys are installed.', $space->space->name)), $space->phase());
+   180   448x          $space->recordSent($number, $eliciting);
+   181   448x          $this->recovery->sent(new SentPacket($number, $space->space, $now, \strlen($packet), $eliciting, $eliciting || $size !== false, $frames));
    182
+   183   448x          return $packet;
    184             }
    185
+   186   448x      private static function header(Space $space, string $dcid, string $scid, string $token): int
    187             {
    188                 return match ($space) {
+   189   448x              Space::Initial => 1 + 4 + 1 + \strlen($dcid) + 1 + \strlen($scid) + VarInt::length(\strlen($token)) + \strlen($token) + 2,
+   190   394x              Space::Handshake => 1 + 4 + 1 + \strlen($dcid) + 1 + \strlen($scid) + 2,
+   191   448x              Space::Application => 1 + \strlen($dcid),
    192                 };
    193             }
    194         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
