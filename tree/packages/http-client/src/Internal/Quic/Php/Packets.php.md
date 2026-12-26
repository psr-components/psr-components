[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Packets.php`

# `packages/http-client/src/Internal/Quic/Php/Packets.php`

**100.0%** of lines covered: 118 of 118.

[View on GitHub](https://github.com/psr-components/psr-components/blob/02abb694690723993067f68e3ca1f7c0da219a86/packages/http-client/src/Internal/Quic/Php/Packets.php) at `02abb69`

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
+    25   869x      public static function split(string $datagram, int $shortDcidLength): array
     26             {
+    27   869x          $packets = [];
     28
+    29   869x          while ($datagram !== '') {
+    30   868x              $header = self::parse($datagram, $shortDcidLength);
     31
+    32   868x              if ($header === null) {
+    33   164x                  break;
     34                     }
     35
+    36   710x              $packets[] = substr($datagram, 0, $header['end']);
+    37   710x              $datagram = substr($datagram, $header['end']);
     38                 }
     39
+    40   869x          return $packets;
     41             }
     42
     43             /** @return array{PacketType, string}|null */
+    44   746x      public static function peek(string $packet, int $shortDcidLength): ?array
     45             {
+    46   746x          $header = self::parse($packet, $shortDcidLength);
     47
+    48   746x          return $header === null ? null : [$header['type'], $header['dcid']];
     49             }
     50
     51             /**
     52              * @param (Closure(bool, int): ?Keys)|null $phases
     53              */
+    54   748x      public static function open(string $packet, Keys $keys, int $largestReceived, int $shortDcidLength, ?Closure $phases = null): ?Packet
     55             {
+    56   748x          $header = self::parse($packet, $shortDcidLength);
     57
+    58   748x          if ($header === null || $header['type'] === PacketType::Retry || $header['type'] === PacketType::VersionNegotiation) {
+    59    18x              return null;
     60                 }
     61
+    62   731x          $pnOffset = $header['offset'];
+    63   731x          $end = $header['end'];
     64
+    65   731x          if ($pnOffset + 4 + self::SAMPLE_LENGTH > $end) {
+    66    51x              return null;
     67                 }
     68
+    69   688x          $long = $header['type'] !== PacketType::OneRtt;
+    70   688x          $mask = $keys->mask(substr($packet, $pnOffset + 4, self::SAMPLE_LENGTH));
+    71   688x          $first = \ord($packet[0]) ^ (\ord($mask[0]) & ($long ? 0x0f : 0x1f));
+    72   688x          $pnLength = ($first & 0x03) + 1;
+    73   688x          $truncated = 0;
     74
+    75   688x          for ($i = 0; $i < $pnLength; ++$i) {
+    76   688x              $truncated = ($truncated << 8) | (\ord($packet[$pnOffset + $i]) ^ \ord($mask[1 + $i]));
     77                 }
     78
+    79   688x          $packetNumber = PacketNumber::decode($truncated, 8 * $pnLength, $largestReceived + 1);
+    80   688x          $unprotected = \chr($first & 0xff) . substr($packet, 1, $pnOffset - 1) . self::unmaskPacketNumber($packet, $pnOffset, $pnLength, $mask);
+    81   688x          $aead = $long || !$phases instanceof Closure ? $keys : $phases(($first & 0x04) !== 0, $packetNumber);
+    82   688x          $payload = $aead?->open($packetNumber, $unprotected, substr($packet, $pnOffset + $pnLength, $end - $pnOffset - $pnLength));
     83
+    84   688x          if ($payload === null) {
+    85    82x              return null;
     86                 }
     87
+    88   618x          if (($first & ($long ? 0x0c : 0x18)) !== 0) {
+    89     3x              throw new ProtocolError(TransportError::ProtocolViolation, 'The peer set reserved header bits in a packet it protected; close the connection and report the peer.');
     90                 }
     91
+    92   615x          return new Packet(
+    93   615x              $header['type'],
+    94   615x              self::VERSION,
+    95   615x              $header['dcid'],
+    96   615x              $header['scid'],
+    97   615x              $header['token'],
+    98   615x              $packetNumber,
+    99   615x              !$long && ($first & 0x04) !== 0,
+   100   615x              $payload,
+   101   615x          );
    102             }
    103
+   104   649x      public static function seal(PacketType $type, string $dcid, string $scid, string $token, int $packetNumber, int $largestAcked, string $payload, Keys $keys, bool $keyPhase = false): string
    105             {
+   106   649x          $encoded = PacketNumber::encode($packetNumber, $largestAcked);
+   107   649x          $pnLength = \strlen($encoded);
+   108   649x          $payload = str_pad($payload, 4 - $pnLength, "\0");
+   109   649x          $protectedLength = $pnLength + \strlen($payload) + self::TAG_LENGTH;
    110
+   111   646x          $header = match ($type) {
+   112   649x              PacketType::Initial => \chr(0xc0 | ($pnLength - 1) & 0xff) . pack('N', self::VERSION) . self::connectionIds($dcid, $scid) . Wire::vector($token) . VarInt::encode($protectedLength),
+   113   601x              PacketType::Handshake => \chr(0xe0 | ($pnLength - 1) & 0xff) . pack('N', self::VERSION) . self::connectionIds($dcid, $scid) . VarInt::encode($protectedLength),
+   114   530x              PacketType::OneRtt => \chr((0x40 | ($keyPhase ? 0x04 : 0) | ($pnLength - 1)) & 0xff) . $dcid,
+   115     3x              default => throw new LogicException(sprintf('A client cannot seal a %s packet; seal Initial, Handshake or 1-RTT packets only.', $type->name)),
    116                 };
+   117   646x          $pnOffset = \strlen($header);
+   118   646x          $header .= $encoded;
+   119   646x          $sealed = $keys->seal($packetNumber, $header, $payload);
+   120   646x          $mask = $keys->mask(substr($sealed, 4 - $pnLength, self::SAMPLE_LENGTH));
+   121   646x          $header[0] = \chr((\ord($header[0]) ^ (\ord($mask[0]) & ($type === PacketType::OneRtt ? 0x1f : 0x0f))) & 0xff);
    122
+   123   646x          for ($i = 0; $i < $pnLength; ++$i) {
+   124   646x              $header[$pnOffset + $i] = \chr((\ord($header[$pnOffset + $i]) ^ \ord($mask[1 + $i])) & 0xff);
    125                 }
    126
+   127   646x          return $header . $sealed;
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
+   171   688x      private static function unmaskPacketNumber(string $packet, int $pnOffset, int $pnLength, string $mask): string
    172             {
+   173   688x          $bytes = '';
    174
+   175   688x          for ($i = 0; $i < $pnLength; ++$i) {
+   176   688x              $bytes .= \chr((\ord($packet[$pnOffset + $i]) ^ \ord($mask[1 + $i])) & 0xff);
    177                 }
    178
+   179   688x          return $bytes;
    180             }
    181
+   182   637x      private static function connectionIds(string $dcid, string $scid): string
    183             {
+   184   637x          return \chr(\strlen($dcid) & 0xff) . $dcid . \chr(\strlen($scid) & 0xff) . $scid;
    185             }
    186
    187             /** @return array{type: PacketType, dcid: string, scid: string, token: string, offset: int, end: int}|null */
+   188   903x      private static function parse(string $packet, int $shortDcidLength): ?array
    189             {
+   190   903x          if ($packet === '') {
+   191     3x              return null;
    192                 }
    193
+   194   902x          $first = \ord($packet[0]);
    195
+   196   902x          if (($first & 0x80) === 0) {
+   197   645x              if (($first & 0x40) === 0 || \strlen($packet) < 1 + $shortDcidLength) {
+   198    25x                  return null;
    199                     }
    200
+   201   626x              return ['type' => PacketType::OneRtt, 'dcid' => substr($packet, 1, $shortDcidLength), 'scid' => '', 'token' => '', 'offset' => 1 + $shortDcidLength, 'end' => \strlen($packet)];
    202                 }
    203
    204                 try {
+   205   755x              return self::parseLong($packet, $first);
+   206    16x          } catch (ProtocolError) {
+   207    16x              return null;
    208                 }
    209             }
    210
    211             /** @return array{type: PacketType, dcid: string, scid: string, token: string, offset: int, end: int}|null */
+   212   755x      private static function parseLong(string $packet, int $first): ?array
    213             {
+   214   755x          $buffer = new Buffer($packet);
+   215   755x          $buffer->u8();
+   216   755x          $version = $buffer->u32();
    217
+   218   749x          if ($version !== 0 && $version !== self::VERSION) {
+   219   127x              return null;
    220                 }
    221
+   222   626x          $dcid = $buffer->bytes($buffer->u8());
+   223   625x          $scid = $buffer->bytes($buffer->u8());
    224
+   225   624x          if ($version === 0) {
+   226    14x              return ['type' => PacketType::VersionNegotiation, 'dcid' => $dcid, 'scid' => $scid, 'token' => '', 'offset' => $buffer->offset(), 'end' => \strlen($packet)];
    227                 }
    228
+   229   619x          if (($first & 0x40) === 0 || \strlen($dcid) > self::MAX_CONNECTION_ID_LENGTH || \strlen($scid) > self::MAX_CONNECTION_ID_LENGTH) {
+   230     3x              return null;
    231                 }
    232
+   233   616x          $type = match (($first >> 4) & 0x03) {
+   234   604x              0 => PacketType::Initial,
+   235     1x              1 => PacketType::ZeroRtt,
+   236   580x              2 => PacketType::Handshake,
+   237    13x              default => PacketType::Retry,
    238                 };
    239
+   240   616x          if ($type === PacketType::ZeroRtt) {
+   241     1x              return null;
    242                 }
    243
+   244   615x          if ($type === PacketType::Retry) {
+   245    13x              return ['type' => $type, 'dcid' => $dcid, 'scid' => $scid, 'token' => '', 'offset' => $buffer->offset(), 'end' => \strlen($packet)];
    246                 }
    247
+   248   614x          $token = $type === PacketType::Initial ? $buffer->bytes($buffer->varint()) : '';
+   249   612x          $length = $buffer->varint();
+   250   611x          $offset = $buffer->offset();
+   251   611x          $buffer->bytes($length);
    252
+   253   610x          return ['type' => $type, 'dcid' => $dcid, 'scid' => $scid, 'token' => $token, 'offset' => $offset, 'end' => $offset + $length];
    254             }
    255         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
