[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Packets.php`

# `packages/http-client/src/Internal/Quic/Php/Packets.php`

**100.0%** of lines covered: 118 of 118.

[View on GitHub](https://github.com/psr-components/psr-components/blob/999cced9e4574403523e93006c90cf758bb79ce6/packages/http-client/src/Internal/Quic/Php/Packets.php) at `999cced`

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
      9
     10         /**
     11          * @internal
     12          */
     13         final class Packets
     14         {
     15             private const int VERSION = 1;
     16
     17             private const int MAX_CONNECTION_ID_LENGTH = 20;
     18
     19             private const int SAMPLE_LENGTH = 16;
     20
     21             private const int TAG_LENGTH = 16;
     22
     23             /** @return list<string> */
+    24   428x      public static function split(string $datagram, int $shortDcidLength): array
     25             {
+    26   428x          $packets = [];
     27
+    28   428x          while ($datagram !== '') {
+    29   427x              $header = self::parse($datagram, $shortDcidLength);
     30
+    31   427x              if ($header === null) {
+    32   164x                  break;
     33                     }
     34
+    35   269x              $packets[] = substr($datagram, 0, $header['end']);
+    36   269x              $datagram = substr($datagram, $header['end']);
     37                 }
     38
+    39   428x          return $packets;
     40             }
     41
     42             /** @return array{PacketType, string}|null */
+    43   305x      public static function peek(string $packet, int $shortDcidLength): ?array
     44             {
+    45   305x          $header = self::parse($packet, $shortDcidLength);
     46
+    47   305x          return $header === null ? null : [$header['type'], $header['dcid']];
     48             }
     49
     50             /**
     51              * @param (Closure(bool, int): ?Keys)|null $phases
     52              */
+    53   309x      public static function open(string $packet, Keys $keys, int $largestReceived, int $shortDcidLength, ?Closure $phases = null): ?Packet
     54             {
+    55   309x          $header = self::parse($packet, $shortDcidLength);
     56
+    57   309x          if ($header === null || $header['type'] === PacketType::Retry || $header['type'] === PacketType::VersionNegotiation) {
+    58    18x              return null;
     59                 }
     60
+    61   292x          $pnOffset = $header['offset'];
+    62   292x          $end = $header['end'];
     63
+    64   292x          if ($pnOffset + 4 + self::SAMPLE_LENGTH > $end) {
+    65    48x              return null;
     66                 }
     67
+    68   249x          $long = $header['type'] !== PacketType::OneRtt;
+    69   249x          $mask = $keys->mask(substr($packet, $pnOffset + 4, self::SAMPLE_LENGTH));
+    70   249x          $first = \ord($packet[0]) ^ (\ord($mask[0]) & ($long ? 0x0f : 0x1f));
+    71   249x          $pnLength = ($first & 0x03) + 1;
+    72   249x          $truncated = 0;
     73
+    74   249x          for ($i = 0; $i < $pnLength; ++$i) {
+    75   249x              $truncated = ($truncated << 8) | (\ord($packet[$pnOffset + $i]) ^ \ord($mask[1 + $i]));
     76                 }
     77
+    78   249x          $packetNumber = PacketNumber::decode($truncated, 8 * $pnLength, $largestReceived + 1);
+    79   249x          $unprotected = \chr($first & 0xff) . substr($packet, 1, $pnOffset - 1) . self::unmaskPacketNumber($packet, $pnOffset, $pnLength, $mask);
+    80   249x          $aead = $long || !$phases instanceof Closure ? $keys : $phases(($first & 0x04) !== 0, $packetNumber);
+    81   249x          $payload = $aead?->open($packetNumber, $unprotected, substr($packet, $pnOffset + $pnLength, $end - $pnOffset - $pnLength));
     82
+    83   249x          if ($payload === null) {
+    84    83x              return null;
     85                 }
     86
+    87   179x          if (($first & ($long ? 0x0c : 0x18)) !== 0) {
+    88     3x              throw new ProtocolError(TransportError::ProtocolViolation, 'The peer set reserved header bits in a packet it protected; close the connection and report the peer.');
     89                 }
     90
+    91   176x          return new Packet(
+    92   176x              $header['type'],
+    93   176x              self::VERSION,
+    94   176x              $header['dcid'],
+    95   176x              $header['scid'],
+    96   176x              $header['token'],
+    97   176x              $packetNumber,
+    98   176x              !$long && ($first & 0x04) !== 0,
+    99   176x              $payload,
+   100   176x          );
    101             }
    102
+   103   182x      public static function seal(PacketType $type, string $dcid, string $scid, string $token, int $packetNumber, int $largestAcked, string $payload, Keys $keys, bool $keyPhase = false): string
    104             {
+   105   182x          $encoded = PacketNumber::encode($packetNumber, $largestAcked);
+   106   182x          $pnLength = \strlen($encoded);
+   107   182x          $payload = str_pad($payload, 4 - $pnLength, "\0");
+   108   182x          $protectedLength = $pnLength + \strlen($payload) + self::TAG_LENGTH;
    109
+   110   179x          $header = match ($type) {
+   111   182x              PacketType::Initial => \chr(0xc0 | ($pnLength - 1) & 0xff) . pack('N', self::VERSION) . self::connectionIds($dcid, $scid) . Wire::vector($token) . Wire::varint($protectedLength),
+   112   169x              PacketType::Handshake => \chr(0xe0 | ($pnLength - 1) & 0xff) . pack('N', self::VERSION) . self::connectionIds($dcid, $scid) . Wire::varint($protectedLength),
+   113   141x              PacketType::OneRtt => \chr((0x40 | ($keyPhase ? 0x04 : 0) | ($pnLength - 1)) & 0xff) . $dcid,
+   114     3x              default => throw new LogicException(sprintf('A client cannot seal a %s packet; seal Initial, Handshake or 1-RTT packets only.', $type->name)),
    115                 };
+   116   179x          $pnOffset = \strlen($header);
+   117   179x          $header .= $encoded;
+   118   179x          $sealed = $keys->seal($packetNumber, $header, $payload);
+   119   179x          $mask = $keys->mask(substr($sealed, 4 - $pnLength, self::SAMPLE_LENGTH));
+   120   179x          $header[0] = \chr((\ord($header[0]) ^ (\ord($mask[0]) & ($type === PacketType::OneRtt ? 0x1f : 0x0f))) & 0xff);
    121
+   122   179x          for ($i = 0; $i < $pnLength; ++$i) {
+   123   179x              $header[$pnOffset + $i] = \chr((\ord($header[$pnOffset + $i]) ^ \ord($mask[1 + $i])) & 0xff);
    124                 }
    125
+   126   179x          return $header . $sealed;
    127             }
    128
    129             /** @return array{scid: string, token: string, tag: string}|null */
+   130    10x      public static function retry(string $packet): ?array
    131             {
+   132    10x          $header = self::parse($packet, 0);
    133
+   134    10x          if ($header === null || $header['type'] !== PacketType::Retry || $header['end'] - $header['offset'] < self::TAG_LENGTH) {
+   135     2x              return null;
    136                 }
    137
+   138    10x          return [
+   139    10x              'scid' => $header['scid'],
+   140    10x              'token' => substr($packet, $header['offset'], -self::TAG_LENGTH),
+   141    10x              'tag' => substr($packet, -self::TAG_LENGTH),
+   142    10x          ];
    143             }
    144
    145             /** @return list<int>|null */
+   146     5x      public static function versions(string $packet): ?array
    147             {
+   148     5x          $header = self::parse($packet, 0);
    149
+   150     5x          if ($header === null || $header['type'] !== PacketType::VersionNegotiation) {
+   151     2x              return null;
    152                 }
    153
+   154     5x          $list = substr($packet, $header['offset']);
    155
+   156     5x          if ($list === '' || \strlen($list) % 4 !== 0) {
+   157     1x              return null;
    158                 }
    159
+   160     5x          $buffer = new Buffer($list);
+   161     5x          $versions = [];
    162
+   163     5x          while (!$buffer->done()) {
+   164     5x              $versions[] = $buffer->u32();
    165                 }
    166
+   167     5x          return $versions;
    168             }
    169
+   170   249x      private static function unmaskPacketNumber(string $packet, int $pnOffset, int $pnLength, string $mask): string
    171             {
+   172   249x          $bytes = '';
    173
+   174   249x          for ($i = 0; $i < $pnLength; ++$i) {
+   175   249x              $bytes .= \chr((\ord($packet[$pnOffset + $i]) ^ \ord($mask[1 + $i])) & 0xff);
    176                 }
    177
+   178   249x          return $bytes;
    179             }
    180
+   181   171x      private static function connectionIds(string $dcid, string $scid): string
    182             {
+   183   171x          return \chr(\strlen($dcid) & 0xff) . $dcid . \chr(\strlen($scid) & 0xff) . $scid;
    184             }
    185
    186             /** @return array{type: PacketType, dcid: string, scid: string, token: string, offset: int, end: int}|null */
+   187   459x      private static function parse(string $packet, int $shortDcidLength): ?array
    188             {
+   189   459x          if ($packet === '') {
+   190     3x              return null;
    191                 }
    192
+   193   458x          $first = \ord($packet[0]);
    194
+   195   458x          if (($first & 0x80) === 0) {
+   196   266x              if (($first & 0x40) === 0 || \strlen($packet) < 1 + $shortDcidLength) {
+   197    24x                  return null;
    198                     }
    199
+   200   247x              return ['type' => PacketType::OneRtt, 'dcid' => substr($packet, 1, $shortDcidLength), 'scid' => '', 'token' => '', 'offset' => 1 + $shortDcidLength, 'end' => \strlen($packet)];
    201                 }
    202
    203                 try {
+   204   313x              return self::parseLong($packet, $first);
+   205    16x          } catch (ProtocolError) {
+   206    16x              return null;
    207                 }
    208             }
    209
    210             /** @return array{type: PacketType, dcid: string, scid: string, token: string, offset: int, end: int}|null */
+   211   313x      private static function parseLong(string $packet, int $first): ?array
    212             {
+   213   313x          $buffer = new Buffer($packet);
+   214   313x          $buffer->u8();
+   215   313x          $version = $buffer->u32();
    216
+   217   307x          if ($version !== 0 && $version !== self::VERSION) {
+   218   128x              return null;
    219                 }
    220
+   221   184x          $dcid = $buffer->bytes($buffer->u8());
+   222   183x          $scid = $buffer->bytes($buffer->u8());
    223
+   224   182x          if ($version === 0) {
+   225     7x              return ['type' => PacketType::VersionNegotiation, 'dcid' => $dcid, 'scid' => $scid, 'token' => '', 'offset' => $buffer->offset(), 'end' => \strlen($packet)];
    226                 }
    227
+   228   181x          if (($first & 0x40) === 0 || \strlen($dcid) > self::MAX_CONNECTION_ID_LENGTH || \strlen($scid) > self::MAX_CONNECTION_ID_LENGTH) {
+   229     3x              return null;
    230                 }
    231
+   232   178x          $type = match (($first >> 4) & 0x03) {
+   233   167x              0 => PacketType::Initial,
+   234     1x              1 => PacketType::ZeroRtt,
+   235   160x              2 => PacketType::Handshake,
+   236    11x              default => PacketType::Retry,
    237                 };
    238
+   239   178x          if ($type === PacketType::ZeroRtt) {
+   240     1x              return null;
    241                 }
    242
+   243   177x          if ($type === PacketType::Retry) {
+   244    11x              return ['type' => $type, 'dcid' => $dcid, 'scid' => $scid, 'token' => '', 'offset' => $buffer->offset(), 'end' => \strlen($packet)];
    245                 }
    246
+   247   176x          $token = $type === PacketType::Initial ? $buffer->bytes($buffer->varint()) : '';
+   248   174x          $length = $buffer->varint();
+   249   173x          $offset = $buffer->offset();
+   250   173x          $buffer->bytes($length);
    251
+   252   172x          return ['type' => $type, 'dcid' => $dcid, 'scid' => $scid, 'token' => $token, 'offset' => $offset, 'end' => $offset + $length];
    253             }
    254         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
