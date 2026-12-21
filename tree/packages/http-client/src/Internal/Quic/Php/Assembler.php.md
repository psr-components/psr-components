[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Assembler.php`

# `packages/http-client/src/Internal/Quic/Php/Assembler.php`

**100.0%** of lines covered: 74 of 74.

[View on GitHub](https://github.com/psr-components/psr-components/blob/999cced9e4574403523e93006c90cf758bb79ce6/packages/http-client/src/Internal/Quic/Php/Assembler.php) at `999cced`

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
     13
     14         /**
     15          * @internal
     16          */
     17         final readonly class Assembler
     18         {
     19             public const int MAX_DATAGRAM = 1_200;
     20
     21             private const int TAG_LENGTH = 16;
     22
     23             private const int MAX_PACKET_NUMBER_LENGTH = 4;
     24
     25             private const int CRYPTO_FRAME_OVERHEAD = 11;
     26
     27             private const int STREAM_FRAME_OVERHEAD = 19;
     28
     29             private const string PING = "\x01";
     30
     31             private const int MAX_ACK_ONLY = 16;
     32
+    33   156x      public function __construct(private Recovery $recovery, private NewReno $cc, private int $ackDelayExponent, private int $maxAckDelayNs) {}
     34
     35             /**
     36              * @param list<PacketSpace> $spaces
     37              * @param Closure(int): ?Stream $streams
     38              */
+    39   155x      public function datagram(array $spaces, string $dcid, string $scid, string $token, int $now, Closure $streams): ?string
     40             {
+    41   155x          $open = $this->cc->canSend(self::MAX_DATAGRAM);
+    42   155x          $drafts = [];
+    43   155x          $room = self::MAX_DATAGRAM;
     44
+    45   155x          foreach ($spaces as $space) {
+    46   155x              if (!$space->write() instanceof Keys) {
+    47   154x                  continue;
     48                     }
     49
+    50   155x              $overhead = self::header($space->space, $dcid, $scid, $token) + self::MAX_PACKET_NUMBER_LENGTH + self::TAG_LENGTH;
+    51   155x              $draft = $this->draft($space, $room - $overhead, $open || $space->probes > 0, $now, $streams);
     52
+    53   155x              if ($draft !== null) {
+    54   155x                  $drafts[] = $draft;
+    55   155x                  $room -= $overhead + \strlen($draft[2]);
     56                     }
     57                 }
     58
+    59   155x          return $drafts === [] ? null : $this->seal($drafts, $dcid, $scid, $token, $now);
     60             }
     61
+    62   155x      public function due(PacketSpace $space): ?int
     63             {
+    64   155x          return $space->acks->due($space->space === Space::Application ? $this->maxAckDelayNs : 0);
     65             }
     66
+    67    25x      public function close(PacketSpace $space, ConnectionClose $frame, string $dcid, string $scid, string $token, int $now): string
     68             {
+    69    25x          return $this->seal([[$space, [], FrameCodec::encode($frame), false]], $dcid, $scid, $token, $now);
     70             }
     71
     72             /**
     73              * @param Closure(int): ?Stream $streams
     74              *
     75              * @return array{PacketSpace, list<object>, string, bool}|null
     76              */
+    77   155x      private function draft(PacketSpace $space, int $budget, bool $elicit, int $now, Closure $streams): ?array
     78             {
+    79   155x          $due = $this->due($space);
+    80   155x          $ack = $due === null ? null : $space->acks->frame($now, $this->ackDelayExponent);
+    81   155x          $payload = $ack instanceof Ack ? FrameCodec::encode($ack) : '';
     82
+    83   155x          if (\strlen($payload) > $budget) {
+    84     1x              $ack = null;
+    85     1x              $payload = '';
     86                 }
     87
+    88   155x          $frames = [];
     89
+    90   155x          while ($elicit && ($crypto = $space->nextCrypto($budget - \strlen($payload) - self::CRYPTO_FRAME_OVERHEAD)) instanceof Crypto) {
+    91   155x              $frames[] = $crypto;
+    92   155x              $payload .= FrameCodec::encode($crypto);
     93                 }
     94
+    95   155x          while ($elicit && ($control = $space->nextControl($budget - \strlen($payload))) !== null) {
+    96    35x              $frames[] = $control;
+    97    35x              $payload .= FrameCodec::encode($control);
     98                 }
     99
+   100   155x          while ($elicit && $space->space === Space::Application && ($room = $budget - \strlen($payload) - self::STREAM_FRAME_OVERHEAD) > 0 && ($stream = $streams($room)) instanceof Stream) {
+   101    34x              $frames[] = $stream;
+   102    34x              $payload .= FrameCodec::encode($stream);
    103                 }
    104
+   105   155x          $eliciting = $frames !== [];
    106
+   107   155x          if (!$eliciting && ($space->probes > 0 || ($elicit && $space->space === Space::Application && $ack instanceof Ack && $due <= $now && $space->ackOnly() >= self::MAX_ACK_ONLY))) {
+   108    28x              $payload .= self::PING;
+   109    28x              $eliciting = true;
    110                 }
    111
+   112   155x          if (!$eliciting && (!$ack instanceof Ack || $due > $now)) {
+   113   155x              return null;
    114                 }
    115
+   116   155x          if ($ack instanceof Ack) {
+   117   133x              $frames[] = $ack;
+   118   133x              $space->ackSent($ack);
    119                 }
    120
+   121   155x          if ($eliciting && $space->probes > 0) {
+   122    29x              --$space->probes;
    123                 }
    124
+   125   155x          return [$space, $frames, $payload, $eliciting];
    126             }
    127
    128             /**
    129              * @param non-empty-list<array{PacketSpace, list<object>, string, bool}> $drafts
    130              */
+   131   156x      private function seal(array $drafts, string $dcid, string $scid, string $token, int $now): string
    132             {
+   133   156x          $padded = null;
    134
+   135   156x          if (array_any($drafts, static fn(array $draft): bool => $draft[0]->space === Space::Initial)) {
+   136   156x              $sizes = array_map(static fn(array $draft): int => \strlen($draft[2]), $drafts);
+   137   156x              $padded = array_keys($sizes, max($sizes), true)[0];
    138                 }
    139
+   140   156x          $sealed = [];
+   141   156x          $room = self::MAX_DATAGRAM;
    142
+   143   156x          foreach ($drafts as $index => [$space, $frames, $payload, $eliciting]) {
+   144   156x              if ($index !== $padded) {
+   145   146x                  $sealed[$index] = $this->packet($space, $frames, $payload, $eliciting, false, $dcid, $scid, $token, $now);
+   146   146x                  $room -= \strlen($sealed[$index]);
    147                     }
    148                 }
    149
+   150   156x          if ($padded !== null) {
+   151   156x              [$space, $frames, $payload, $eliciting] = $drafts[$padded];
+   152   156x              $sealed[$padded] = $this->packet($space, $frames, $payload, $eliciting, $room, $dcid, $scid, $token, $now);
    153                 }
    154
+   155   156x          ksort($sealed);
    156
+   157   156x          return implode('', $sealed);
    158             }
    159
    160             /**
    161              * @param list<object> $frames
    162              */
+   163   156x      private function packet(PacketSpace $space, array $frames, string $payload, bool $eliciting, int|false $size, string $dcid, string $scid, string $token, int $now): string
    164             {
+   165   156x          $number = $space->nextNumber();
+   166   156x          $type = match ($space->space) {
+   167   156x              Space::Initial => PacketType::Initial,
+   168   146x              Space::Handshake => PacketType::Handshake,
+   169   111x              Space::Application => PacketType::OneRtt,
    170                 };
+   171   156x          $token = $type === PacketType::Initial ? $token : '';
    172
+   173   156x          if ($size !== false) {
+   174   156x              $length = \strlen(PacketNumber::encode($number, $space->largestAcked()));
+   175   156x              $payload = str_pad($payload, $size - self::header($space->space, $dcid, $scid, $token) - $length - self::TAG_LENGTH, "\0");
    176                 }
    177
+   178   156x          $packet = Packets::seal($type, $dcid, $scid, $token, $number, $space->largestAcked(), $payload, $space->write() ?? throw new LogicException(sprintf('The %s space has no keys to seal a packet with; assemble packets only in spaces whose keys are installed.', $space->space->name)), $space->phase());
+   179   156x          $space->recordSent($number, $eliciting);
+   180   156x          $this->recovery->sent(new SentPacket($number, $space->space, $now, \strlen($packet), $eliciting, $eliciting || $size !== false, $frames));
    181
+   182   156x          return $packet;
    183             }
    184
+   185   156x      private static function header(Space $space, string $dcid, string $scid, string $token): int
    186             {
    187                 return match ($space) {
+   188   156x              Space::Initial => 1 + 4 + 1 + \strlen($dcid) + 1 + \strlen($scid) + Wire::varintLength(\strlen($token)) + \strlen($token) + 2,
+   189   133x              Space::Handshake => 1 + 4 + 1 + \strlen($dcid) + 1 + \strlen($scid) + 2,
+   190   156x              Space::Application => 1 + \strlen($dcid),
    191                 };
    192             }
    193         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
