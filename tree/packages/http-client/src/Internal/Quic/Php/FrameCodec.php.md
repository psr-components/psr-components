[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `FrameCodec.php`

# `packages/http-client/src/Internal/Quic/Php/FrameCodec.php`

**100.0%** of lines covered: 117 of 117.

[View on GitHub](https://github.com/psr-components/psr-components/blob/e0a16b11aeaeaf92954cc37583981416bd5b5799/packages/http-client/src/Internal/Quic/Php/FrameCodec.php) at `e0a16b1`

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
     28         use PsrComponents\Http\Client\Internal\Quic\VarInt;
     29
     30         /**
     31          * @internal
     32          */
     33         final class FrameCodec
     34         {
     35             private const int MAX_STREAM_COUNT = 1 << 60;
     36
     37             private const int MAX_CONNECTION_ID_LENGTH = 20;
     38
     39             private const int HIGHEST_FRAME_TYPE = 0x1e;
     40
     41             private const array HANDSHAKE_FRAME_TYPES = [0x00, 0x01, 0x02, 0x03, 0x06, 0x1c];
     42
     43             /**
     44              * @return list<object>
     45              */
+    46   626x      public static function parse(string $payload, PacketType $type): array
     47             {
+    48   623x          $restricted = match ($type) {
+    49   626x              PacketType::Initial, PacketType::Handshake => true,
+    50   550x              PacketType::OneRtt => false,
+    51     3x              default => throw new LogicException(sprintf('%s packets carry no frames this client processes; do not pass them to FrameCodec::parse().', $type->name)),
     52                 };
     53
+    54   623x          if ($payload === '') {
+    55     2x              throw new ProtocolError(TransportError::ProtocolViolation, 'The packet carried no frames; close the connection with PROTOCOL_VIOLATION.');
     56                 }
     57
+    58   622x          $buffer = new Buffer($payload);
+    59   622x          $frames = [];
     60
+    61   622x          while (!$buffer->done()) {
+    62   622x              $frames[] = self::frame($buffer, $payload, $restricted);
     63                 }
     64
+    65   592x          return $frames;
     66             }
     67
+    68   602x      public static function encode(object $frame): string
     69             {
     70                 return match (true) {
+    71   602x              $frame instanceof Padding => "\x00",
+    72   601x              $frame instanceof Ping => "\x01",
+    73   600x              $frame instanceof Ack => self::encodeAck($frame),
+    74   595x              $frame instanceof ResetStream => "\x04" . VarInt::encode($frame->streamId) . VarInt::encode($frame->errorCode) . VarInt::encode($frame->finalSize),
+    75   590x              $frame instanceof StopSending => "\x05" . VarInt::encode($frame->streamId) . VarInt::encode($frame->errorCode),
+    76   582x              $frame instanceof Crypto => "\x06" . VarInt::encode($frame->offset) . Wire::vector($frame->data),
+    77   539x              $frame instanceof NewToken => "\x07" . Wire::vector($frame->token),
+    78   538x              $frame instanceof Stream => chr(0x0a | ($frame->offset > 0 ? 0x04 : 0) | ($frame->fin ? 0x01 : 0)) . VarInt::encode($frame->streamId) . ($frame->offset > 0 ? VarInt::encode($frame->offset) : '') . Wire::vector($frame->data),
+    79   327x              $frame instanceof MaxData => "\x10" . VarInt::encode($frame->maximum),
+    80   326x              $frame instanceof MaxStreamData => "\x11" . VarInt::encode($frame->streamId) . VarInt::encode($frame->maximum),
+    81   324x              $frame instanceof MaxStreams => ($frame->bidi ? "\x12" : "\x13") . VarInt::encode($frame->maximum),
+    82   322x              $frame instanceof DataBlocked => "\x14" . VarInt::encode($frame->limit),
+    83   321x              $frame instanceof StreamDataBlocked => "\x15" . VarInt::encode($frame->streamId) . VarInt::encode($frame->limit),
+    84   305x              $frame instanceof StreamsBlocked => ($frame->bidi ? "\x16" : "\x17") . VarInt::encode($frame->limit),
+    85   302x              $frame instanceof NewConnectionId => "\x18" . VarInt::encode($frame->sequence) . VarInt::encode($frame->retirePriorTo) . pack('C', strlen($frame->connectionId)) . $frame->connectionId . $frame->resetToken,
+    86   299x              $frame instanceof RetireConnectionId => "\x19" . VarInt::encode($frame->sequence),
+    87   297x              $frame instanceof PathChallenge => "\x1a" . $frame->data,
+    88   296x              $frame instanceof PathResponse => "\x1b" . $frame->data,
+    89   295x              $frame instanceof ConnectionClose => $frame->application
+    90    85x                  ? "\x1d" . VarInt::encode($frame->code) . Wire::vector($frame->reason)
+    91   150x                  : "\x1c" . VarInt::encode($frame->code) . VarInt::encode($frame->frameType) . Wire::vector($frame->reason),
+    92   167x              $frame instanceof HandshakeDone => "\x1e",
+    93   602x              default => throw new LogicException(sprintf('%s is not a QUIC frame; encode only the classes in the Frames namespace.', $frame::class)),
     94                 };
     95             }
     96
+    97   622x      private static function frame(Buffer $buffer, string $payload, bool $restricted): object
     98             {
+    99   622x          $start = $buffer->offset();
+   100   622x          $type = $buffer->varint();
    101
+   102   621x          if ($buffer->offset() - $start !== VarInt::length($type)) {
+   103     4x              throw new ProtocolError(TransportError::ProtocolViolation, sprintf('Frame type 0x%x is not in its shortest encoding; close the connection with PROTOCOL_VIOLATION.', $type), $type);
    104                 }
    105
+   106   618x          if ($type > self::HIGHEST_FRAME_TYPE) {
+   107     6x              throw new ProtocolError(TransportError::FrameEncodingError, sprintf('Unknown frame type 0x%x; close the connection with FRAME_ENCODING_ERROR.', $type), $type);
    108                 }
    109
+   110   614x          if ($restricted && !in_array($type, self::HANDSHAKE_FRAME_TYPES, true)) {
+   111    25x              throw new ProtocolError(TransportError::ProtocolViolation, sprintf('Frame type 0x%x is not allowed in an Initial or Handshake packet; close the connection with PROTOCOL_VIOLATION.', $type), $type);
    112                 }
    113
    114                 return match (true) {
+   115   614x              $type === 0x00 => self::padding($buffer, $payload, $start),
+   116   612x              $type === 0x01 => new Ping(),
+   117   609x              $type <= 0x03 => self::ack($buffer, $type),
+   118   596x              $type === 0x04 => new ResetStream($buffer->varint(), $buffer->varint(), $buffer->varint()),
+   119   592x              $type === 0x05 => new StopSending($buffer->varint(), $buffer->varint()),
+   120   590x              $type === 0x06 => self::crypto($buffer),
+   121   524x              $type === 0x07 => self::newToken($buffer),
+   122   521x              $type <= 0x0f => self::stream($buffer, $type),
+   123   504x              $type === 0x10 => new MaxData($buffer->varint()),
+   124   502x              $type === 0x11 => new MaxStreamData($buffer->varint(), $buffer->varint()),
+   125   500x              $type <= 0x13 => new MaxStreams(self::streamCount($buffer, $type), $type === 0x12),
+   126   493x              $type === 0x14 => new DataBlocked($buffer->varint()),
+   127   491x              $type === 0x15 => new StreamDataBlocked($buffer->varint(), $buffer->varint()),
+   128   489x              $type <= 0x17 => new StreamsBlocked(self::streamCount($buffer, $type), $type === 0x16),
+   129   483x              $type === 0x18 => self::newConnectionId($buffer),
+   130   473x              $type === 0x19 => new RetireConnectionId($buffer->varint()),
+   131   471x              $type === 0x1a => new PathChallenge($buffer->bytes(8)),
+   132   468x              $type === 0x1b => new PathResponse($buffer->bytes(8)),
+   133   466x              $type <= 0x1d => self::connectionClose($buffer, $type),
+   134   592x              default => new HandshakeDone(),
    135                 };
    136             }
    137
+   138   229x      private static function padding(Buffer $buffer, string $payload, int $start): Padding
    139             {
+   140   229x          $run = strspn($payload, "\0", $start);
+   141   229x          $buffer->bytes($run - 1);
    142
+   143   229x          return new Padding();
    144             }
    145
+   146   521x      private static function ack(Buffer $buffer, int $type): Ack
    147             {
+   148   521x          $largest = $buffer->varint();
+   149   521x          $delay = $buffer->varint();
+   150   521x          $count = $buffer->varint();
+   151   521x          $low = $largest - $buffer->varint();
    152
+   153   521x          if ($low < 0) {
+   154     2x              throw new ProtocolError(TransportError::FrameEncodingError, "An ACK frame's first range reaches below packet number 0; close the connection with FRAME_ENCODING_ERROR.", $type);
    155                 }
    156
+   157   520x          $ranges = [[$low, $largest]];
    158
+   159   520x          for ($i = 0; $i < $count; ++$i) {
+   160    38x              $high = $low - $buffer->varint() - 2;
+   161    38x              $low = $high - $buffer->varint();
    162
+   163    38x              if ($low < 0) {
+   164     3x                  throw new ProtocolError(TransportError::FrameEncodingError, "An ACK frame's ranges reach below packet number 0; close the connection with FRAME_ENCODING_ERROR.", $type);
    165                     }
    166
+   167    36x              $ranges[] = [$low, $high];
    168                 }
    169
+   170   518x          return new Ack($largest, $delay, $ranges, $type === 0x03 ? [$buffer->varint(), $buffer->varint(), $buffer->varint()] : null);
    171             }
    172
+   173   515x      private static function encodeAck(Ack $ack): string
    174             {
+   175   515x          $low = $ack->ranges[0][0];
+   176   515x          $encoded = VarInt::encode($ack->largest) . VarInt::encode($ack->delay) . VarInt::encode(count($ack->ranges) - 1) . VarInt::encode($ack->largest - $low);
    177
+   178   515x          foreach (array_slice($ack->ranges, 1) as [$rangeLow, $rangeHigh]) {
+   179    42x              $encoded .= VarInt::encode($low - $rangeHigh - 2) . VarInt::encode($rangeHigh - $rangeLow);
+   180    42x              $low = $rangeLow;
    181                 }
    182
+   183   515x          if ($ack->ecn === null) {
+   184   513x              return "\x02" . $encoded;
    185                 }
    186
+   187     3x          return "\x03" . $encoded . VarInt::encode($ack->ecn[0]) . VarInt::encode($ack->ecn[1]) . VarInt::encode($ack->ecn[2]);
    188             }
    189
+   190   527x      private static function crypto(Buffer $buffer): Crypto
    191             {
+   192   527x          $offset = $buffer->varint();
+   193   526x          $data = $buffer->bytes($buffer->varint());
+   194   524x          self::checkEnd($offset, $data, 0x06);
    195
+   196   523x          return new Crypto($offset, $data);
    197             }
    198
+   199   369x      private static function stream(Buffer $buffer, int $type): Stream
    200             {
+   201   369x          $streamId = $buffer->varint();
+   202   369x          $offset = ($type & 0x04) !== 0 ? $buffer->varint() : 0;
+   203   369x          $data = ($type & 0x02) !== 0 ? $buffer->bytes($buffer->varint()) : $buffer->rest();
+   204   368x          self::checkEnd($offset, $data, $type);
    205
+   206   367x          return new Stream($streamId, $offset, $data, ($type & 0x01) !== 0);
    207             }
    208
+   209   534x      private static function checkEnd(int $offset, string $data, int $type): void
    210             {
+   211   534x          if ($offset + strlen($data) > VarInt::MAX) {
+   212     2x              throw new ProtocolError(TransportError::FrameEncodingError, "A frame's offset plus length exceeds 2^62 - 1; close the connection with FRAME_ENCODING_ERROR.", $type);
    213                 }
    214             }
    215
+   216     5x      private static function newToken(Buffer $buffer): NewToken
    217             {
+   218     5x          $token = $buffer->bytes($buffer->varint());
    219
+   220     5x          if ($token === '') {
+   221     1x              throw new ProtocolError(TransportError::FrameEncodingError, 'A NEW_TOKEN frame carried an empty token; close the connection with FRAME_ENCODING_ERROR.', 0x07);
    222                 }
    223
+   224     4x          return new NewToken($token);
    225             }
    226
+   227    28x      private static function streamCount(Buffer $buffer, int $type): int
    228             {
+   229    28x          $count = $buffer->varint();
    230
+   231    28x          if ($count > self::MAX_STREAM_COUNT) {
+   232     5x              throw new ProtocolError(TransportError::FrameEncodingError, 'A stream count exceeds 2^60; close the connection with FRAME_ENCODING_ERROR.', $type);
    233                 }
    234
+   235    24x          return $count;
    236             }
    237
+   238    14x      private static function newConnectionId(Buffer $buffer): NewConnectionId
    239             {
+   240    14x          $sequence = $buffer->varint();
+   241    14x          $retirePriorTo = $buffer->varint();
+   242    14x          $length = $buffer->u8();
    243
+   244    14x          if ($length < 1 || $length > self::MAX_CONNECTION_ID_LENGTH) {
+   245     3x              throw new ProtocolError(TransportError::FrameEncodingError, sprintf('A NEW_CONNECTION_ID frame carried a connection ID of %d bytes; it must be 1 to 20, so close the connection with FRAME_ENCODING_ERROR.', $length), 0x18);
    246                 }
    247
+   248    12x          if ($retirePriorTo > $sequence) {
+   249     2x              throw new ProtocolError(TransportError::FrameEncodingError, 'A NEW_CONNECTION_ID frame retires past its own sequence number; close the connection with FRAME_ENCODING_ERROR.', 0x18);
    250                 }
    251
+   252    11x          return new NewConnectionId($sequence, $retirePriorTo, $buffer->bytes($length), $buffer->bytes(16));
    253             }
    254
+   255    83x      private static function connectionClose(Buffer $buffer, int $type): ConnectionClose
    256             {
+   257    83x          $code = $buffer->varint();
+   258    83x          $frameType = $type === 0x1c ? $buffer->varint() : 0;
    259
+   260    83x          return new ConnectionClose($type === 0x1d, $code, $frameType, $buffer->bytes($buffer->varint()));
    261             }
    262         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
