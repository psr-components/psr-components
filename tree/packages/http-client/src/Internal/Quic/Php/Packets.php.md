[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Packets.php`

# `packages/http-client/src/Internal/Quic/Php/Packets.php`

**100.0%** of lines covered: 118 of 118.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-client/src/Internal/Quic/Php/Packets.php) at `7d2aeea`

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
      9         use PsrComponents\Http\Client\Internal\Quic\VarInt;
     10
     11         /**
     12          * @internal
     13          */
     14         final class Packets
     15         {
     16             private const int VERSION = 1;
     17
     18             private const int MAX_CONNECTION_ID_LENGTH = 20;
     19
     20             private const int SAMPLE_LENGTH = 16;
     21
     22             private const int TAG_LENGTH = 16;
     23
     24             /** @return list<string> */
+    25   881x      public static function split(string $datagram, int $shortDcidLength): array
     26             {
+    27   881x          $packets = [];
     28
+    29   881x          while ($datagram !== '') {
+    30   880x              $header = self::parse($datagram, $shortDcidLength);
     31
+    32   880x              if ($header === null) {
+    33   164x                  break;
     34                     }
     35
+    36   722x              $packets[] = substr($datagram, 0, $header['end']);
+    37   722x              $datagram = substr($datagram, $header['end']);
     38                 }
     39
+    40   881x          return $packets;
     41             }
     42
     43             /** @return array{PacketType, string}|null */
+    44   758x      public static function peek(string $packet, int $shortDcidLength): ?array
     45             {
+    46   758x          $header = self::parse($packet, $shortDcidLength);
     47
+    48   758x          return $header === null ? null : [$header['type'], $header['dcid']];
     49             }
     50
     51             /**
     52              * @param (Closure(bool, int): ?Keys)|null $phases
     53              */
+    54   760x      public static function open(string $packet, Keys $keys, int $largestReceived, int $shortDcidLength, ?Closure $phases = null): ?Packet
     55             {
+    56   760x          $header = self::parse($packet, $shortDcidLength);
     57
+    58   760x          if ($header === null || $header['type'] === PacketType::Retry || $header['type'] === PacketType::VersionNegotiation) {
+    59    18x              return null;
     60                 }
     61
+    62   743x          $pnOffset = $header['offset'];
+    63   743x          $end = $header['end'];
     64
+    65   743x          if ($pnOffset + 4 + self::SAMPLE_LENGTH > $end) {
+    66    51x              return null;
     67                 }
     68
+    69   700x          $long = $header['type'] !== PacketType::OneRtt;
+    70   700x          $mask = $keys->mask(substr($packet, $pnOffset + 4, self::SAMPLE_LENGTH));
+    71   700x          $first = \ord($packet[0]) ^ (\ord($mask[0]) & ($long ? 0x0f : 0x1f));
+    72   700x          $pnLength = ($first & 0x03) + 1;
+    73   700x          $truncated = 0;
     74
+    75   700x          for ($i = 0; $i < $pnLength; ++$i) {
+    76   700x              $truncated = ($truncated << 8) | (\ord($packet[$pnOffset + $i]) ^ \ord($mask[1 + $i]));
     77                 }
     78
+    79   700x          $packetNumber = PacketNumber::decode($truncated, 8 * $pnLength, $largestReceived + 1);
+    80   700x          $unprotected = \chr($first & 0xff) . substr($packet, 1, $pnOffset - 1) . self::unmaskPacketNumber($packet, $pnOffset, $pnLength, $mask);
+    81   700x          $aead = $long || !$phases instanceof Closure ? $keys : $phases(($first & 0x04) !== 0, $packetNumber);
+    82   700x          $payload = $aead?->open($packetNumber, $unprotected, substr($packet, $pnOffset + $pnLength, $end - $pnOffset - $pnLength));
     83
+    84   700x          if ($payload === null) {
+    85    82x              return null;
     86                 }
     87
+    88   630x          if (($first & ($long ? 0x0c : 0x18)) !== 0) {
+    89     3x              throw new ProtocolError(TransportError::ProtocolViolation, 'The peer set reserved header bits in a packet it protected; close the connection and report the peer.');
     90                 }
     91
+    92   627x          return new Packet(
+    93   627x              $header['type'],
+    94   627x              self::VERSION,
+    95   627x              $header['dcid'],
+    96   627x              $header['scid'],
+    97   627x              $header['token'],
+    98   627x              $packetNumber,
+    99   627x              !$long && ($first & 0x04) !== 0,
+   100   627x              $payload,
+   101   627x          );
    102             }
    103
+   104   675x      public static function seal(PacketType $type, string $dcid, string $scid, string $token, int $packetNumber, int $largestAcked, string $payload, Keys $keys, bool $keyPhase = false): string
    105             {
+   106   675x          $encoded = PacketNumber::encode($packetNumber, $largestAcked);
+   107   675x          $pnLength = \strlen($encoded);
+   108   675x          $payload = str_pad($payload, 4 - $pnLength, "\0");
+   109   675x          $protectedLength = $pnLength + \strlen($payload) + self::TAG_LENGTH;
    110
+   111   672x          $header = match ($type) {
+   112   675x              PacketType::Initial => \chr(0xc0 | ($pnLength - 1) & 0xff) . pack('N', self::VERSION) . self::connectionIds($dcid, $scid) . Wire::vector($token) . VarInt::encode($protectedLength),
+   113   613x              PacketType::Handshake => \chr(0xe0 | ($pnLength - 1) & 0xff) . pack('N', self::VERSION) . self::connectionIds($dcid, $scid) . VarInt::encode($protectedLength),
+   114   541x              PacketType::OneRtt => \chr((0x40 | ($keyPhase ? 0x04 : 0) | ($pnLength - 1)) & 0xff) . $dcid,
+   115     3x              default => throw new LogicException(sprintf('A client cannot seal a %s packet; seal Initial, Handshake or 1-RTT packets only.', $type->name)),
    116                 };
+   117   672x          $pnOffset = \strlen($header);
+   118   672x          $header .= $encoded;
+   119   672x          $sealed = $keys->seal($packetNumber, $header, $payload);
+   120   672x          $mask = $keys->mask(substr($sealed, 4 - $pnLength, self::SAMPLE_LENGTH));
+   121   672x          $header[0] = \chr((\ord($header[0]) ^ (\ord($mask[0]) & ($type === PacketType::OneRtt ? 0x1f : 0x0f))) & 0xff);
    122
+   123   672x          for ($i = 0; $i < $pnLength; ++$i) {
+   124   672x              $header[$pnOffset + $i] = \chr((\ord($header[$pnOffset + $i]) ^ \ord($mask[1 + $i])) & 0xff);
    125                 }
    126
+   127   672x          return $header . $sealed;
    128             }
    129
    130             /** @return array{scid: string, token: string, tag: string}|null */
+   131    12x      public static function retry(string $packet): ?array
    132             {
+   133    12x          $header = self::parse($packet, 0);
    134
+   135    12x          if ($header === null || $header['type'] !== PacketType::Retry || $header['end'] - $header['offset'] < self::TAG_LENGTH) {
+   136     2x              return null;
    137                 }
    138
+   139    12x          return [
+   140    12x              'scid' => $header['scid'],
+   141    12x              'token' => substr($packet, $header['offset'], -self::TAG_LENGTH),
+   142    12x              'tag' => substr($packet, -self::TAG_LENGTH),
+   143    12x          ];
    144             }
    145
    146             /** @return list<int>|null */
+   147    12x      public static function versions(string $packet): ?array
    148             {
+   149    12x          $header = self::parse($packet, 0);
    150
+   151    12x          if ($header === null || $header['type'] !== PacketType::VersionNegotiation) {
+   152     2x              return null;
    153                 }
    154
+   155    12x          $list = substr($packet, $header['offset']);
    156
+   157    12x          if ($list === '' || \strlen($list) % 4 !== 0) {
+   158     1x              return null;
    159                 }
    160
+   161    12x          $buffer = new Buffer($list);
+   162    12x          $versions = [];
    163
+   164    12x          while (!$buffer->done()) {
+   165    12x              $versions[] = $buffer->u32();
    166                 }
    167
+   168    12x          return $versions;
    169             }
    170
+   171   700x      private static function unmaskPacketNumber(string $packet, int $pnOffset, int $pnLength, string $mask): string
    172             {
+   173   700x          $bytes = '';
    174
+   175   700x          for ($i = 0; $i < $pnLength; ++$i) {
+   176   700x              $bytes .= \chr((\ord($packet[$pnOffset + $i]) ^ \ord($mask[1 + $i])) & 0xff);
    177                 }
    178
+   179   700x          return $bytes;
    180             }
    181
+   182   663x      private static function connectionIds(string $dcid, string $scid): string
    183             {
+   184   663x          return \chr(\strlen($dcid) & 0xff) . $dcid . \chr(\strlen($scid) & 0xff) . $scid;
    185             }
    186
    187             /** @return array{type: PacketType, dcid: string, scid: string, token: string, offset: int, end: int}|null */
+   188   915x      private static function parse(string $packet, int $shortDcidLength): ?array
    189             {
+   190   915x          if ($packet === '') {
+   191     3x              return null;
    192                 }
    193
+   194   914x          $first = \ord($packet[0]);
    195
+   196   914x          if (($first & 0x80) === 0) {
+   197   652x              if (($first & 0x40) === 0 || \strlen($packet) < 1 + $shortDcidLength) {
+   198    25x                  return null;
    199                     }
    200
+   201   633x              return ['type' => PacketType::OneRtt, 'dcid' => substr($packet, 1, $shortDcidLength), 'scid' => '', 'token' => '', 'offset' => 1 + $shortDcidLength, 'end' => \strlen($packet)];
    202                 }
    203
    204                 try {
+   205   767x              return self::parseLong($packet, $first);
+   206    16x          } catch (ProtocolError) {
+   207    16x              return null;
    208                 }
    209             }
    210
    211             /** @return array{type: PacketType, dcid: string, scid: string, token: string, offset: int, end: int}|null */
+   212   767x      private static function parseLong(string $packet, int $first): ?array
    213             {
+   214   767x          $buffer = new Buffer($packet);
+   215   767x          $buffer->u8();
+   216   767x          $version = $buffer->u32();
    217
+   218   761x          if ($version !== 0 && $version !== self::VERSION) {
+   219   127x              return null;
    220                 }
    221
+   222   638x          $dcid = $buffer->bytes($buffer->u8());
+   223   637x          $scid = $buffer->bytes($buffer->u8());
    224
+   225   636x          if ($version === 0) {
+   226    14x              return ['type' => PacketType::VersionNegotiation, 'dcid' => $dcid, 'scid' => $scid, 'token' => '', 'offset' => $buffer->offset(), 'end' => \strlen($packet)];
    227                 }
    228
+   229   631x          if (($first & 0x40) === 0 || \strlen($dcid) > self::MAX_CONNECTION_ID_LENGTH || \strlen($scid) > self::MAX_CONNECTION_ID_LENGTH) {
+   230     3x              return null;
    231                 }
    232
+   233   628x          $type = match (($first >> 4) & 0x03) {
+   234   616x              0 => PacketType::Initial,
+   235     1x              1 => PacketType::ZeroRtt,
+   236   592x              2 => PacketType::Handshake,
+   237    13x              default => PacketType::Retry,
    238                 };
    239
+   240   628x          if ($type === PacketType::ZeroRtt) {
+   241     1x              return null;
    242                 }
    243
+   244   627x          if ($type === PacketType::Retry) {
+   245    13x              return ['type' => $type, 'dcid' => $dcid, 'scid' => $scid, 'token' => '', 'offset' => $buffer->offset(), 'end' => \strlen($packet)];
    246                 }
    247
+   248   626x          $token = $type === PacketType::Initial ? $buffer->bytes($buffer->varint()) : '';
+   249   624x          $length = $buffer->varint();
+   250   623x          $offset = $buffer->offset();
+   251   623x          $buffer->bytes($length);
    252
+   253   622x          return ['type' => $type, 'dcid' => $dcid, 'scid' => $scid, 'token' => $token, 'offset' => $offset, 'end' => $offset + $length];
    254             }
    255         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
