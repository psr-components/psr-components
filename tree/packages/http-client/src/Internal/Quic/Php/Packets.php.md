[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Packets.php`

# `packages/http-client/src/Internal/Quic/Php/Packets.php`

**100.0%** of lines covered: 118 of 118.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4a5ccf33526c5fcd42569773039d4b91c673ebe/packages/http-client/src/Internal/Quic/Php/Packets.php) at `b4a5ccf`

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
+    25   738x      public static function split(string $datagram, int $shortDcidLength): array
     26             {
+    27   738x          $packets = [];
     28
+    29   738x          while ($datagram !== '') {
+    30   737x              $header = self::parse($datagram, $shortDcidLength);
     31
+    32   737x              if ($header === null) {
+    33   163x                  break;
     34                     }
     35
+    36   579x              $packets[] = substr($datagram, 0, $header['end']);
+    37   579x              $datagram = substr($datagram, $header['end']);
     38                 }
     39
+    40   738x          return $packets;
     41             }
     42
     43             /** @return array{PacketType, string}|null */
+    44   615x      public static function peek(string $packet, int $shortDcidLength): ?array
     45             {
+    46   615x          $header = self::parse($packet, $shortDcidLength);
     47
+    48   615x          return $header === null ? null : [$header['type'], $header['dcid']];
     49             }
     50
     51             /**
     52              * @param (Closure(bool, int): ?Keys)|null $phases
     53              */
+    54   619x      public static function open(string $packet, Keys $keys, int $largestReceived, int $shortDcidLength, ?Closure $phases = null): ?Packet
     55             {
+    56   619x          $header = self::parse($packet, $shortDcidLength);
     57
+    58   619x          if ($header === null || $header['type'] === PacketType::Retry || $header['type'] === PacketType::VersionNegotiation) {
+    59    18x              return null;
     60                 }
     61
+    62   602x          $pnOffset = $header['offset'];
+    63   602x          $end = $header['end'];
     64
+    65   602x          if ($pnOffset + 4 + self::SAMPLE_LENGTH > $end) {
+    66    48x              return null;
     67                 }
     68
+    69   559x          $long = $header['type'] !== PacketType::OneRtt;
+    70   559x          $mask = $keys->mask(substr($packet, $pnOffset + 4, self::SAMPLE_LENGTH));
+    71   559x          $first = \ord($packet[0]) ^ (\ord($mask[0]) & ($long ? 0x0f : 0x1f));
+    72   559x          $pnLength = ($first & 0x03) + 1;
+    73   559x          $truncated = 0;
     74
+    75   559x          for ($i = 0; $i < $pnLength; ++$i) {
+    76   559x              $truncated = ($truncated << 8) | (\ord($packet[$pnOffset + $i]) ^ \ord($mask[1 + $i]));
     77                 }
     78
+    79   559x          $packetNumber = PacketNumber::decode($truncated, 8 * $pnLength, $largestReceived + 1);
+    80   559x          $unprotected = \chr($first & 0xff) . substr($packet, 1, $pnOffset - 1) . self::unmaskPacketNumber($packet, $pnOffset, $pnLength, $mask);
+    81   559x          $aead = $long || !$phases instanceof Closure ? $keys : $phases(($first & 0x04) !== 0, $packetNumber);
+    82   559x          $payload = $aead?->open($packetNumber, $unprotected, substr($packet, $pnOffset + $pnLength, $end - $pnOffset - $pnLength));
     83
+    84   559x          if ($payload === null) {
+    85    80x              return null;
     86                 }
     87
+    88   489x          if (($first & ($long ? 0x0c : 0x18)) !== 0) {
+    89     3x              throw new ProtocolError(TransportError::ProtocolViolation, 'The peer set reserved header bits in a packet it protected; close the connection and report the peer.');
     90                 }
     91
+    92   486x          return new Packet(
+    93   486x              $header['type'],
+    94   486x              self::VERSION,
+    95   486x              $header['dcid'],
+    96   486x              $header['scid'],
+    97   486x              $header['token'],
+    98   486x              $packetNumber,
+    99   486x              !$long && ($first & 0x04) !== 0,
+   100   486x              $payload,
+   101   486x          );
    102             }
    103
+   104   510x      public static function seal(PacketType $type, string $dcid, string $scid, string $token, int $packetNumber, int $largestAcked, string $payload, Keys $keys, bool $keyPhase = false): string
    105             {
+   106   510x          $encoded = PacketNumber::encode($packetNumber, $largestAcked);
+   107   510x          $pnLength = \strlen($encoded);
+   108   510x          $payload = str_pad($payload, 4 - $pnLength, "\0");
+   109   510x          $protectedLength = $pnLength + \strlen($payload) + self::TAG_LENGTH;
    110
+   111   507x          $header = match ($type) {
+   112   510x              PacketType::Initial => \chr(0xc0 | ($pnLength - 1) & 0xff) . pack('N', self::VERSION) . self::connectionIds($dcid, $scid) . Wire::vector($token) . VarInt::encode($protectedLength),
+   113   477x              PacketType::Handshake => \chr(0xe0 | ($pnLength - 1) & 0xff) . pack('N', self::VERSION) . self::connectionIds($dcid, $scid) . VarInt::encode($protectedLength),
+   114   427x              PacketType::OneRtt => \chr((0x40 | ($keyPhase ? 0x04 : 0) | ($pnLength - 1)) & 0xff) . $dcid,
+   115     3x              default => throw new LogicException(sprintf('A client cannot seal a %s packet; seal Initial, Handshake or 1-RTT packets only.', $type->name)),
    116                 };
+   117   507x          $pnOffset = \strlen($header);
+   118   507x          $header .= $encoded;
+   119   507x          $sealed = $keys->seal($packetNumber, $header, $payload);
+   120   507x          $mask = $keys->mask(substr($sealed, 4 - $pnLength, self::SAMPLE_LENGTH));
+   121   507x          $header[0] = \chr((\ord($header[0]) ^ (\ord($mask[0]) & ($type === PacketType::OneRtt ? 0x1f : 0x0f))) & 0xff);
    122
+   123   507x          for ($i = 0; $i < $pnLength; ++$i) {
+   124   507x              $header[$pnOffset + $i] = \chr((\ord($header[$pnOffset + $i]) ^ \ord($mask[1 + $i])) & 0xff);
    125                 }
    126
+   127   507x          return $header . $sealed;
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
+   171   559x      private static function unmaskPacketNumber(string $packet, int $pnOffset, int $pnLength, string $mask): string
    172             {
+   173   559x          $bytes = '';
    174
+   175   559x          for ($i = 0; $i < $pnLength; ++$i) {
+   176   559x              $bytes .= \chr((\ord($packet[$pnOffset + $i]) ^ \ord($mask[1 + $i])) & 0xff);
    177                 }
    178
+   179   559x          return $bytes;
    180             }
    181
+   182   499x      private static function connectionIds(string $dcid, string $scid): string
    183             {
+   184   499x          return \chr(\strlen($dcid) & 0xff) . $dcid . \chr(\strlen($scid) & 0xff) . $scid;
    185             }
    186
    187             /** @return array{type: PacketType, dcid: string, scid: string, token: string, offset: int, end: int}|null */
+   188   769x      private static function parse(string $packet, int $shortDcidLength): ?array
    189             {
+   190   769x          if ($packet === '') {
+   191     3x              return null;
    192                 }
    193
+   194   768x          $first = \ord($packet[0]);
    195
+   196   768x          if (($first & 0x80) === 0) {
+   197   546x              if (($first & 0x40) === 0 || \strlen($packet) < 1 + $shortDcidLength) {
+   198    24x                  return null;
    199                     }
    200
+   201   527x              return ['type' => PacketType::OneRtt, 'dcid' => substr($packet, 1, $shortDcidLength), 'scid' => '', 'token' => '', 'offset' => 1 + $shortDcidLength, 'end' => \strlen($packet)];
    202                 }
    203
    204                 try {
+   205   623x              return self::parseLong($packet, $first);
+   206    16x          } catch (ProtocolError) {
+   207    16x              return null;
    208                 }
    209             }
    210
    211             /** @return array{type: PacketType, dcid: string, scid: string, token: string, offset: int, end: int}|null */
+   212   623x      private static function parseLong(string $packet, int $first): ?array
    213             {
+   214   623x          $buffer = new Buffer($packet);
+   215   623x          $buffer->u8();
+   216   623x          $version = $buffer->u32();
    217
+   218   617x          if ($version !== 0 && $version !== self::VERSION) {
+   219   127x              return null;
    220                 }
    221
+   222   494x          $dcid = $buffer->bytes($buffer->u8());
+   223   493x          $scid = $buffer->bytes($buffer->u8());
    224
+   225   492x          if ($version === 0) {
+   226     9x              return ['type' => PacketType::VersionNegotiation, 'dcid' => $dcid, 'scid' => $scid, 'token' => '', 'offset' => $buffer->offset(), 'end' => \strlen($packet)];
    227                 }
    228
+   229   491x          if (($first & 0x40) === 0 || \strlen($dcid) > self::MAX_CONNECTION_ID_LENGTH || \strlen($scid) > self::MAX_CONNECTION_ID_LENGTH) {
+   230     3x              return null;
    231                 }
    232
+   233   488x          $type = match (($first >> 4) & 0x03) {
+   234   477x              0 => PacketType::Initial,
+   235     1x              1 => PacketType::ZeroRtt,
+   236   460x              2 => PacketType::Handshake,
+   237    13x              default => PacketType::Retry,
    238                 };
    239
+   240   488x          if ($type === PacketType::ZeroRtt) {
+   241     1x              return null;
    242                 }
    243
+   244   487x          if ($type === PacketType::Retry) {
+   245    13x              return ['type' => $type, 'dcid' => $dcid, 'scid' => $scid, 'token' => '', 'offset' => $buffer->offset(), 'end' => \strlen($packet)];
    246                 }
    247
+   248   486x          $token = $type === PacketType::Initial ? $buffer->bytes($buffer->varint()) : '';
+   249   484x          $length = $buffer->varint();
+   250   483x          $offset = $buffer->offset();
+   251   483x          $buffer->bytes($length);
    252
+   253   482x          return ['type' => $type, 'dcid' => $dcid, 'scid' => $scid, 'token' => $token, 'offset' => $offset, 'end' => $offset + $length];
    254             }
    255         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
