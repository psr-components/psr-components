[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Packets.php`

# `packages/http-client/src/Internal/Quic/Php/Packets.php`

**100.0%** of lines covered: 118 of 118.

[View on GitHub](https://github.com/psr-components/psr-components/blob/41f66074262d33cb4528052ed64af98d2387a96e/packages/http-client/src/Internal/Quic/Php/Packets.php) at `41f6607`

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
+    25   707x      public static function split(string $datagram, int $shortDcidLength): array
     26             {
+    27   707x          $packets = [];
     28
+    29   707x          while ($datagram !== '') {
+    30   706x              $header = self::parse($datagram, $shortDcidLength);
     31
+    32   706x              if ($header === null) {
+    33   163x                  break;
     34                     }
     35
+    36   548x              $packets[] = substr($datagram, 0, $header['end']);
+    37   548x              $datagram = substr($datagram, $header['end']);
     38                 }
     39
+    40   707x          return $packets;
     41             }
     42
     43             /** @return array{PacketType, string}|null */
+    44   584x      public static function peek(string $packet, int $shortDcidLength): ?array
     45             {
+    46   584x          $header = self::parse($packet, $shortDcidLength);
     47
+    48   584x          return $header === null ? null : [$header['type'], $header['dcid']];
     49             }
     50
     51             /**
     52              * @param (Closure(bool, int): ?Keys)|null $phases
     53              */
+    54   588x      public static function open(string $packet, Keys $keys, int $largestReceived, int $shortDcidLength, ?Closure $phases = null): ?Packet
     55             {
+    56   588x          $header = self::parse($packet, $shortDcidLength);
     57
+    58   588x          if ($header === null || $header['type'] === PacketType::Retry || $header['type'] === PacketType::VersionNegotiation) {
+    59    18x              return null;
     60                 }
     61
+    62   571x          $pnOffset = $header['offset'];
+    63   571x          $end = $header['end'];
     64
+    65   571x          if ($pnOffset + 4 + self::SAMPLE_LENGTH > $end) {
+    66    48x              return null;
     67                 }
     68
+    69   528x          $long = $header['type'] !== PacketType::OneRtt;
+    70   528x          $mask = $keys->mask(substr($packet, $pnOffset + 4, self::SAMPLE_LENGTH));
+    71   528x          $first = \ord($packet[0]) ^ (\ord($mask[0]) & ($long ? 0x0f : 0x1f));
+    72   528x          $pnLength = ($first & 0x03) + 1;
+    73   528x          $truncated = 0;
     74
+    75   528x          for ($i = 0; $i < $pnLength; ++$i) {
+    76   528x              $truncated = ($truncated << 8) | (\ord($packet[$pnOffset + $i]) ^ \ord($mask[1 + $i]));
     77                 }
     78
+    79   528x          $packetNumber = PacketNumber::decode($truncated, 8 * $pnLength, $largestReceived + 1);
+    80   528x          $unprotected = \chr($first & 0xff) . substr($packet, 1, $pnOffset - 1) . self::unmaskPacketNumber($packet, $pnOffset, $pnLength, $mask);
+    81   528x          $aead = $long || !$phases instanceof Closure ? $keys : $phases(($first & 0x04) !== 0, $packetNumber);
+    82   528x          $payload = $aead?->open($packetNumber, $unprotected, substr($packet, $pnOffset + $pnLength, $end - $pnOffset - $pnLength));
     83
+    84   528x          if ($payload === null) {
+    85    80x              return null;
     86                 }
     87
+    88   458x          if (($first & ($long ? 0x0c : 0x18)) !== 0) {
+    89     3x              throw new ProtocolError(TransportError::ProtocolViolation, 'The peer set reserved header bits in a packet it protected; close the connection and report the peer.');
     90                 }
     91
+    92   455x          return new Packet(
+    93   455x              $header['type'],
+    94   455x              self::VERSION,
+    95   455x              $header['dcid'],
+    96   455x              $header['scid'],
+    97   455x              $header['token'],
+    98   455x              $packetNumber,
+    99   455x              !$long && ($first & 0x04) !== 0,
+   100   455x              $payload,
+   101   455x          );
    102             }
    103
+   104   479x      public static function seal(PacketType $type, string $dcid, string $scid, string $token, int $packetNumber, int $largestAcked, string $payload, Keys $keys, bool $keyPhase = false): string
    105             {
+   106   479x          $encoded = PacketNumber::encode($packetNumber, $largestAcked);
+   107   479x          $pnLength = \strlen($encoded);
+   108   479x          $payload = str_pad($payload, 4 - $pnLength, "\0");
+   109   479x          $protectedLength = $pnLength + \strlen($payload) + self::TAG_LENGTH;
    110
+   111   476x          $header = match ($type) {
+   112   479x              PacketType::Initial => \chr(0xc0 | ($pnLength - 1) & 0xff) . pack('N', self::VERSION) . self::connectionIds($dcid, $scid) . Wire::vector($token) . VarInt::encode($protectedLength),
+   113   446x              PacketType::Handshake => \chr(0xe0 | ($pnLength - 1) & 0xff) . pack('N', self::VERSION) . self::connectionIds($dcid, $scid) . VarInt::encode($protectedLength),
+   114   401x              PacketType::OneRtt => \chr((0x40 | ($keyPhase ? 0x04 : 0) | ($pnLength - 1)) & 0xff) . $dcid,
+   115     3x              default => throw new LogicException(sprintf('A client cannot seal a %s packet; seal Initial, Handshake or 1-RTT packets only.', $type->name)),
    116                 };
+   117   476x          $pnOffset = \strlen($header);
+   118   476x          $header .= $encoded;
+   119   476x          $sealed = $keys->seal($packetNumber, $header, $payload);
+   120   476x          $mask = $keys->mask(substr($sealed, 4 - $pnLength, self::SAMPLE_LENGTH));
+   121   476x          $header[0] = \chr((\ord($header[0]) ^ (\ord($mask[0]) & ($type === PacketType::OneRtt ? 0x1f : 0x0f))) & 0xff);
    122
+   123   476x          for ($i = 0; $i < $pnLength; ++$i) {
+   124   476x              $header[$pnOffset + $i] = \chr((\ord($header[$pnOffset + $i]) ^ \ord($mask[1 + $i])) & 0xff);
    125                 }
    126
+   127   476x          return $header . $sealed;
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
+   147     7x      public static function versions(string $packet): ?array
    148             {
+   149     7x          $header = self::parse($packet, 0);
    150
+   151     7x          if ($header === null || $header['type'] !== PacketType::VersionNegotiation) {
+   152     2x              return null;
    153                 }
    154
+   155     7x          $list = substr($packet, $header['offset']);
    156
+   157     7x          if ($list === '' || \strlen($list) % 4 !== 0) {
+   158     1x              return null;
    159                 }
    160
+   161     7x          $buffer = new Buffer($list);
+   162     7x          $versions = [];
    163
+   164     7x          while (!$buffer->done()) {
+   165     7x              $versions[] = $buffer->u32();
    166                 }
    167
+   168     7x          return $versions;
    169             }
    170
+   171   528x      private static function unmaskPacketNumber(string $packet, int $pnOffset, int $pnLength, string $mask): string
    172             {
+   173   528x          $bytes = '';
    174
+   175   528x          for ($i = 0; $i < $pnLength; ++$i) {
+   176   528x              $bytes .= \chr((\ord($packet[$pnOffset + $i]) ^ \ord($mask[1 + $i])) & 0xff);
    177                 }
    178
+   179   528x          return $bytes;
    180             }
    181
+   182   468x      private static function connectionIds(string $dcid, string $scid): string
    183             {
+   184   468x          return \chr(\strlen($dcid) & 0xff) . $dcid . \chr(\strlen($scid) & 0xff) . $scid;
    185             }
    186
    187             /** @return array{type: PacketType, dcid: string, scid: string, token: string, offset: int, end: int}|null */
+   188   738x      private static function parse(string $packet, int $shortDcidLength): ?array
    189             {
+   190   738x          if ($packet === '') {
+   191     3x              return null;
    192                 }
    193
+   194   737x          $first = \ord($packet[0]);
    195
+   196   737x          if (($first & 0x80) === 0) {
+   197   523x              if (($first & 0x40) === 0 || \strlen($packet) < 1 + $shortDcidLength) {
+   198    24x                  return null;
    199                     }
    200
+   201   504x              return ['type' => PacketType::OneRtt, 'dcid' => substr($packet, 1, $shortDcidLength), 'scid' => '', 'token' => '', 'offset' => 1 + $shortDcidLength, 'end' => \strlen($packet)];
    202                 }
    203
    204                 try {
+   205   592x              return self::parseLong($packet, $first);
+   206    16x          } catch (ProtocolError) {
+   207    16x              return null;
    208                 }
    209             }
    210
    211             /** @return array{type: PacketType, dcid: string, scid: string, token: string, offset: int, end: int}|null */
+   212   592x      private static function parseLong(string $packet, int $first): ?array
    213             {
+   214   592x          $buffer = new Buffer($packet);
+   215   592x          $buffer->u8();
+   216   592x          $version = $buffer->u32();
    217
+   218   586x          if ($version !== 0 && $version !== self::VERSION) {
+   219   127x              return null;
    220                 }
    221
+   222   463x          $dcid = $buffer->bytes($buffer->u8());
+   223   462x          $scid = $buffer->bytes($buffer->u8());
    224
+   225   461x          if ($version === 0) {
+   226     9x              return ['type' => PacketType::VersionNegotiation, 'dcid' => $dcid, 'scid' => $scid, 'token' => '', 'offset' => $buffer->offset(), 'end' => \strlen($packet)];
    227                 }
    228
+   229   460x          if (($first & 0x40) === 0 || \strlen($dcid) > self::MAX_CONNECTION_ID_LENGTH || \strlen($scid) > self::MAX_CONNECTION_ID_LENGTH) {
+   230     3x              return null;
    231                 }
    232
+   233   457x          $type = match (($first >> 4) & 0x03) {
+   234   446x              0 => PacketType::Initial,
+   235     1x              1 => PacketType::ZeroRtt,
+   236   432x              2 => PacketType::Handshake,
+   237    13x              default => PacketType::Retry,
    238                 };
    239
+   240   457x          if ($type === PacketType::ZeroRtt) {
+   241     1x              return null;
    242                 }
    243
+   244   456x          if ($type === PacketType::Retry) {
+   245    13x              return ['type' => $type, 'dcid' => $dcid, 'scid' => $scid, 'token' => '', 'offset' => $buffer->offset(), 'end' => \strlen($packet)];
    246                 }
    247
+   248   455x          $token = $type === PacketType::Initial ? $buffer->bytes($buffer->varint()) : '';
+   249   453x          $length = $buffer->varint();
+   250   452x          $offset = $buffer->offset();
+   251   452x          $buffer->bytes($length);
    252
+   253   451x          return ['type' => $type, 'dcid' => $dcid, 'scid' => $scid, 'token' => $token, 'offset' => $offset, 'end' => $offset + $length];
    254             }
    255         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
