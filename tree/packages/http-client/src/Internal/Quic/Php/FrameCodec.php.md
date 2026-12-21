[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `FrameCodec.php`

# `packages/http-client/src/Internal/Quic/Php/FrameCodec.php`

**100.0%** of lines covered: 117 of 117.

[View on GitHub](https://github.com/psr-components/psr-components/blob/999cced9e4574403523e93006c90cf758bb79ce6/packages/http-client/src/Internal/Quic/Php/FrameCodec.php) at `999cced`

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
      7         use LogicException;
      8         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
      9         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
     10         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Crypto;
     11         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\DataBlocked;
     12         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\HandshakeDone;
     13         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxData;
     14         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
     15         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreams;
     16         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\NewConnectionId;
     17         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\NewToken;
     18         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Padding;
     19         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathChallenge;
     20         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathResponse;
     21         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ping;
     22         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
     23         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
     24         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
     25         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
     26         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamDataBlocked;
     27         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamsBlocked;
     28
     29         /**
     30          * @internal
     31          */
     32         final class FrameCodec
     33         {
     34             private const int MAX_STREAM_COUNT = 1 << 60;
     35
     36             private const int MAX_CONNECTION_ID_LENGTH = 20;
     37
     38             private const int HIGHEST_FRAME_TYPE = 0x1e;
     39
     40             private const array HANDSHAKE_FRAME_TYPES = [0x00, 0x01, 0x02, 0x03, 0x06, 0x1c];
     41
     42             /**
     43              * @return list<object>
     44              */
+    45   262x      public static function parse(string $payload, PacketType $type): array
     46             {
+    47   259x          $restricted = match ($type) {
+    48   262x              PacketType::Initial, PacketType::Handshake => true,
+    49   229x              PacketType::OneRtt => false,
+    50     3x              default => throw new LogicException(sprintf('%s packets carry no frames this client processes; do not pass them to FrameCodec::parse().', $type->name)),
     51                 };
     52
+    53   259x          if ($payload === '') {
+    54     2x              throw new ProtocolError(TransportError::ProtocolViolation, 'The packet carried no frames; close the connection with PROTOCOL_VIOLATION.');
     55                 }
     56
+    57   258x          $buffer = new Buffer($payload);
+    58   258x          $frames = [];
     59
+    60   258x          while (!$buffer->done()) {
+    61   258x              $frames[] = self::frame($buffer, $payload, $restricted);
     62                 }
     63
+    64   228x          return $frames;
     65             }
     66
+    67   198x      public static function encode(object $frame): string
     68             {
     69                 return match (true) {
+    70   198x              $frame instanceof Padding => "\x00",
+    71   197x              $frame instanceof Ping => "\x01",
+    72   196x              $frame instanceof Ack => self::encodeAck($frame),
+    73   191x              $frame instanceof ResetStream => "\x04" . Wire::varint($frame->streamId) . Wire::varint($frame->errorCode) . Wire::varint($frame->finalSize),
+    74   189x              $frame instanceof StopSending => "\x05" . Wire::varint($frame->streamId) . Wire::varint($frame->errorCode),
+    75   188x              $frame instanceof Crypto => "\x06" . Wire::varint($frame->offset) . Wire::vector($frame->data),
+    76   173x              $frame instanceof NewToken => "\x07" . Wire::vector($frame->token),
+    77   172x              $frame instanceof Stream => chr(0x0a | ($frame->offset > 0 ? 0x04 : 0) | ($frame->fin ? 0x01 : 0)) . Wire::varint($frame->streamId) . ($frame->offset > 0 ? Wire::varint($frame->offset) : '') . Wire::vector($frame->data),
+    78   165x              $frame instanceof MaxData => "\x10" . Wire::varint($frame->maximum),
+    79   164x              $frame instanceof MaxStreamData => "\x11" . Wire::varint($frame->streamId) . Wire::varint($frame->maximum),
+    80   163x              $frame instanceof MaxStreams => ($frame->bidi ? "\x12" : "\x13") . Wire::varint($frame->maximum),
+    81   161x              $frame instanceof DataBlocked => "\x14" . Wire::varint($frame->limit),
+    82   160x              $frame instanceof StreamDataBlocked => "\x15" . Wire::varint($frame->streamId) . Wire::varint($frame->limit),
+    83   159x              $frame instanceof StreamsBlocked => ($frame->bidi ? "\x16" : "\x17") . Wire::varint($frame->limit),
+    84   156x              $frame instanceof NewConnectionId => "\x18" . Wire::varint($frame->sequence) . Wire::varint($frame->retirePriorTo) . pack('C', strlen($frame->connectionId)) . $frame->connectionId . $frame->resetToken,
+    85   153x              $frame instanceof RetireConnectionId => "\x19" . Wire::varint($frame->sequence),
+    86   151x              $frame instanceof PathChallenge => "\x1a" . $frame->data,
+    87   150x              $frame instanceof PathResponse => "\x1b" . $frame->data,
+    88   149x              $frame instanceof ConnectionClose => $frame->application
+    89    11x                  ? "\x1d" . Wire::varint($frame->code) . Wire::vector($frame->reason)
+    90    42x                  : "\x1c" . Wire::varint($frame->code) . Wire::varint($frame->frameType) . Wire::vector($frame->reason),
+    91   123x              $frame instanceof HandshakeDone => "\x1e",
+    92   198x              default => throw new LogicException(sprintf('%s is not a QUIC frame; encode only the classes in the Frames namespace.', $frame::class)),
     93                 };
     94             }
     95
+    96   258x      private static function frame(Buffer $buffer, string $payload, bool $restricted): object
     97             {
+    98   258x          $start = $buffer->offset();
+    99   258x          $type = $buffer->varint();
    100
+   101   257x          if ($buffer->offset() - $start !== Wire::varintLength($type)) {
+   102     4x              throw new ProtocolError(TransportError::ProtocolViolation, sprintf('Frame type 0x%x is not in its shortest encoding; close the connection with PROTOCOL_VIOLATION.', $type), $type);
    103                 }
    104
+   105   254x          if ($type > self::HIGHEST_FRAME_TYPE) {
+   106     6x              throw new ProtocolError(TransportError::FrameEncodingError, sprintf('Unknown frame type 0x%x; close the connection with FRAME_ENCODING_ERROR.', $type), $type);
    107                 }
    108
+   109   250x          if ($restricted && !in_array($type, self::HANDSHAKE_FRAME_TYPES, true)) {
+   110    25x              throw new ProtocolError(TransportError::ProtocolViolation, sprintf('Frame type 0x%x is not allowed in an Initial or Handshake packet; close the connection with PROTOCOL_VIOLATION.', $type), $type);
    111                 }
    112
    113                 return match (true) {
+   114   250x              $type === 0x00 => self::padding($buffer, $payload, $start),
+   115   248x              $type === 0x01 => new Ping(),
+   116   245x              $type <= 0x03 => self::ack($buffer, $type),
+   117   232x              $type === 0x04 => new ResetStream($buffer->varint(), $buffer->varint(), $buffer->varint()),
+   118   228x              $type === 0x05 => new StopSending($buffer->varint(), $buffer->varint()),
+   119   226x              $type === 0x06 => self::crypto($buffer),
+   120   198x              $type === 0x07 => self::newToken($buffer),
+   121   195x              $type <= 0x0f => self::stream($buffer, $type),
+   122   180x              $type === 0x10 => new MaxData($buffer->varint()),
+   123   178x              $type === 0x11 => new MaxStreamData($buffer->varint(), $buffer->varint()),
+   124   176x              $type <= 0x13 => new MaxStreams(self::streamCount($buffer, $type), $type === 0x12),
+   125   170x              $type === 0x14 => new DataBlocked($buffer->varint()),
+   126   168x              $type === 0x15 => new StreamDataBlocked($buffer->varint(), $buffer->varint()),
+   127   166x              $type <= 0x17 => new StreamsBlocked(self::streamCount($buffer, $type), $type === 0x16),
+   128   160x              $type === 0x18 => self::newConnectionId($buffer),
+   129   150x              $type === 0x19 => new RetireConnectionId($buffer->varint()),
+   130   148x              $type === 0x1a => new PathChallenge($buffer->bytes(8)),
+   131   145x              $type === 0x1b => new PathResponse($buffer->bytes(8)),
+   132   143x              $type <= 0x1d => self::connectionClose($buffer, $type),
+   133   228x              default => new HandshakeDone(),
    134                 };
    135             }
    136
+   137   155x      private static function padding(Buffer $buffer, string $payload, int $start): Padding
    138             {
+   139   155x          $run = strspn($payload, "\0", $start);
+   140   155x          $buffer->bytes($run - 1);
    141
+   142   155x          return new Padding();
    143             }
    144
+   145   161x      private static function ack(Buffer $buffer, int $type): Ack
    146             {
+   147   161x          $largest = $buffer->varint();
+   148   161x          $delay = $buffer->varint();
+   149   161x          $count = $buffer->varint();
+   150   161x          $low = $largest - $buffer->varint();
    151
+   152   161x          if ($low < 0) {
+   153     2x              throw new ProtocolError(TransportError::FrameEncodingError, "An ACK frame's first range reaches below packet number 0; close the connection with FRAME_ENCODING_ERROR.", $type);
    154                 }
    155
+   156   160x          $ranges = [[$low, $largest]];
    157
+   158   160x          for ($i = 0; $i < $count; ++$i) {
+   159    29x              $high = $low - $buffer->varint() - 2;
+   160    29x              $low = $high - $buffer->varint();
    161
+   162    29x              if ($low < 0) {
+   163     3x                  throw new ProtocolError(TransportError::FrameEncodingError, "An ACK frame's ranges reach below packet number 0; close the connection with FRAME_ENCODING_ERROR.", $type);
    164                     }
    165
+   166    27x              $ranges[] = [$low, $high];
    167                 }
    168
+   169   158x          return new Ack($largest, $delay, $ranges, $type === 0x03 ? [$buffer->varint(), $buffer->varint(), $buffer->varint()] : null);
    170             }
    171
+   172   157x      private static function encodeAck(Ack $ack): string
    173             {
+   174   157x          $low = $ack->ranges[0][0];
+   175   157x          $encoded = Wire::varint($ack->largest) . Wire::varint($ack->delay) . Wire::varint(count($ack->ranges) - 1) . Wire::varint($ack->largest - $low);
    176
+   177   157x          foreach (array_slice($ack->ranges, 1) as [$rangeLow, $rangeHigh]) {
+   178    26x              $encoded .= Wire::varint($low - $rangeHigh - 2) . Wire::varint($rangeHigh - $rangeLow);
+   179    26x              $low = $rangeLow;
    180                 }
    181
+   182   157x          if ($ack->ecn === null) {
+   183   155x              return "\x02" . $encoded;
    184                 }
    185
+   186     3x          return "\x03" . $encoded . Wire::varint($ack->ecn[0]) . Wire::varint($ack->ecn[1]) . Wire::varint($ack->ecn[2]);
    187             }
    188
+   189   163x      private static function crypto(Buffer $buffer): Crypto
    190             {
+   191   163x          $offset = $buffer->varint();
+   192   162x          $data = $buffer->bytes($buffer->varint());
+   193   160x          self::checkEnd($offset, $data, 0x06);
    194
+   195   159x          return new Crypto($offset, $data);
    196             }
    197
+   198    61x      private static function stream(Buffer $buffer, int $type): Stream
    199             {
+   200    61x          $streamId = $buffer->varint();
+   201    61x          $offset = ($type & 0x04) !== 0 ? $buffer->varint() : 0;
+   202    61x          $data = ($type & 0x02) !== 0 ? $buffer->bytes($buffer->varint()) : $buffer->rest();
+   203    60x          self::checkEnd($offset, $data, $type);
    204
+   205    59x          return new Stream($streamId, $offset, $data, ($type & 0x01) !== 0);
    206             }
    207
+   208   170x      private static function checkEnd(int $offset, string $data, int $type): void
    209             {
+   210   170x          if ($offset + strlen($data) > Wire::MAX_VARINT) {
+   211     2x              throw new ProtocolError(TransportError::FrameEncodingError, "A frame's offset plus length exceeds 2^62 - 1; close the connection with FRAME_ENCODING_ERROR.", $type);
    212                 }
    213             }
    214
+   215     5x      private static function newToken(Buffer $buffer): NewToken
    216             {
+   217     5x          $token = $buffer->bytes($buffer->varint());
    218
+   219     5x          if ($token === '') {
+   220     1x              throw new ProtocolError(TransportError::FrameEncodingError, 'A NEW_TOKEN frame carried an empty token; close the connection with FRAME_ENCODING_ERROR.', 0x07);
    221                 }
    222
+   223     4x          return new NewToken($token);
    224             }
    225
+   226    16x      private static function streamCount(Buffer $buffer, int $type): int
    227             {
+   228    16x          $count = $buffer->varint();
    229
+   230    16x          if ($count > self::MAX_STREAM_COUNT) {
+   231     5x              throw new ProtocolError(TransportError::FrameEncodingError, 'A stream count exceeds 2^60; close the connection with FRAME_ENCODING_ERROR.', $type);
    232                 }
    233
+   234    12x          return $count;
    235             }
    236
+   237    14x      private static function newConnectionId(Buffer $buffer): NewConnectionId
    238             {
+   239    14x          $sequence = $buffer->varint();
+   240    14x          $retirePriorTo = $buffer->varint();
+   241    14x          $length = $buffer->u8();
    242
+   243    14x          if ($length < 1 || $length > self::MAX_CONNECTION_ID_LENGTH) {
+   244     3x              throw new ProtocolError(TransportError::FrameEncodingError, sprintf('A NEW_CONNECTION_ID frame carried a connection ID of %d bytes; it must be 1 to 20, so close the connection with FRAME_ENCODING_ERROR.', $length), 0x18);
    245                 }
    246
+   247    12x          if ($retirePriorTo > $sequence) {
+   248     2x              throw new ProtocolError(TransportError::FrameEncodingError, 'A NEW_CONNECTION_ID frame retires past its own sequence number; close the connection with FRAME_ENCODING_ERROR.', 0x18);
    249                 }
    250
+   251    11x          return new NewConnectionId($sequence, $retirePriorTo, $buffer->bytes($length), $buffer->bytes(16));
    252             }
    253
+   254    44x      private static function connectionClose(Buffer $buffer, int $type): ConnectionClose
    255             {
+   256    44x          $code = $buffer->varint();
+   257    44x          $frameType = $type === 0x1c ? $buffer->varint() : 0;
    258
+   259    44x          return new ConnectionClose($type === 0x1d, $code, $frameType, $buffer->bytes($buffer->varint()));
    260             }
    261         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
