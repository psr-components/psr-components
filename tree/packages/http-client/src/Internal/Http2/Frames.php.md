[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http2](README.md) / `Frames.php`

# `packages/http-client/src/Internal/Http2/Frames.php`

**100.0%** of lines covered: 71 of 71.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/http-client/src/Internal/Http2/Frames.php) at `b4c370c`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Http2;
      6
      7         use Override;
      8
      9         /**
     10          * @internal
     11          */
     12         final class Frames implements FrameCodec
     13         {
     14             private const int HEADER = 9;
     15
     16             #[Override]
+    17   320x      public function encode(Frame $frame): string
     18             {
+    19   320x          $length = strlen($frame->payload);
     20
+    21   320x          return pack('CnCCN', $length >> 16, $length & 0xffff, $frame->type->value ?? 0xff, $frame->flags, $frame->stream & 0x7fffffff) . $frame->payload;
     22             }
     23
     24             #[Override]
+    25   326x      public function decode(string $buffer, int &$offset, int $maxFrameSize): ?Frame
     26             {
+    27   326x          $available = strlen($buffer) - $offset;
     28
+    29   326x          if ($available < self::HEADER) {
+    30   269x              return null;
     31                 }
     32
+    33   326x          $length = (ord($buffer[$offset]) << 16) | (ord($buffer[$offset + 1]) << 8) | ord($buffer[$offset + 2]);
     34
+    35   326x          if ($length > $maxFrameSize) {
+    36     3x              throw new ProtocolError(ErrorCode::FrameSizeError, sprintf('the server sent a frame of %d bytes, above the maximum of %d', $length, $maxFrameSize));
     37                 }
     38
+    39   325x          if ($available < self::HEADER + $length) {
+    40    13x              return null;
     41                 }
     42
+    43   324x          $stream = (ord($buffer[$offset + 5]) << 24 | ord($buffer[$offset + 6]) << 16 | ord($buffer[$offset + 7]) << 8 | ord($buffer[$offset + 8])) & 0x7fffffff;
+    44   324x          $frame = new Frame(FrameType::tryFrom(ord($buffer[$offset + 3])), ord($buffer[$offset + 4]), $stream, substr($buffer, $offset + self::HEADER, $length));
+    45   324x          $offset += self::HEADER + $length;
     46
+    47   324x          if ($frame->type instanceof FrameType) {
+    48   322x              self::validate($frame, $frame->type);
     49                 }
     50
+    51   304x          return $frame;
     52             }
     53
     54             /** @param array<int, int> $values */
+    55   307x      public static function settings(array $values, bool $ack = false): Frame
     56             {
+    57   307x          $payload = '';
     58
+    59   307x          foreach ($values as $id => $value) {
+    60   303x              $payload .= pack('nN', $id, $value);
     61                 }
     62
+    63   307x          return new Frame(FrameType::Settings, $ack ? Frame::ACK : 0, 0, $payload);
     64             }
     65
     66             /** @return array<int, int> */
+    67   274x      public static function parseSettings(Frame $frame): array
     68             {
+    69   274x          $values = [];
     70
+    71   274x          foreach (str_split($frame->payload, 6) as $entry) {
+    72    49x              if (strlen($entry) === 6) {
+    73    49x                  $values[(ord($entry[0]) << 8) | ord($entry[1])] = self::uint32(substr($entry, 2));
     74                     }
     75                 }
     76
+    77   274x          return $values;
     78             }
     79
+    80   302x      public static function windowUpdate(int $stream, int $increment): Frame
     81             {
+    82   302x          return new Frame(FrameType::WindowUpdate, 0, $stream, pack('N', $increment & 0x7fffffff));
     83             }
     84
+    85    33x      public static function parseWindowUpdate(Frame $frame): int
     86             {
+    87    33x          return self::uint32($frame->payload) & 0x7fffffff;
     88             }
     89
+    90    83x      public static function rst(int $stream, ErrorCode $code): Frame
     91             {
+    92    83x          return new Frame(FrameType::RstStream, 0, $stream, pack('N', $code->value));
     93             }
     94
+    95    60x      public static function parseRst(Frame $frame): ErrorCode|int
     96             {
+    97    60x          $code = self::uint32($frame->payload);
     98
+    99    60x          return ErrorCode::tryFrom($code) ?? $code;
    100             }
    101
+   102    34x      public static function goaway(int $lastStream, ErrorCode $code, string $debug = ''): Frame
    103             {
+   104    34x          return new Frame(FrameType::Goaway, 0, 0, pack('NN', $lastStream & 0x7fffffff, $code->value) . $debug);
    105             }
    106
    107             /** @return array{int, ErrorCode|int, string} */
+   108    33x      public static function parseGoaway(Frame $frame): array
    109             {
+   110    33x          $code = self::uint32(substr($frame->payload, 4, 4));
    111
+   112    33x          return [self::uint32($frame->payload) & 0x7fffffff, ErrorCode::tryFrom($code) ?? $code, substr($frame->payload, 8)];
    113             }
    114
+   115    11x      public static function ping(string $opaque, bool $ack): Frame
    116             {
+   117    11x          return new Frame(FrameType::Ping, $ack ? Frame::ACK : 0, 0, $opaque);
    118             }
    119
    120             /** @return list<Frame> */
+   121   284x      public static function headers(int $stream, string $block, bool $endStream, int $maxFrameSize): array
    122             {
+   123   284x          $pieces = $block === '' ? [''] : str_split($block, max(1, $maxFrameSize));
+   124   284x          $last = count($pieces) - 1;
+   125   284x          $frames = [];
    126
+   127   284x          foreach ($pieces as $index => $piece) {
+   128   284x              $flags = ($index === 0 && $endStream ? Frame::END_STREAM : 0) | ($index === $last ? Frame::END_HEADERS : 0);
+   129   284x              $frames[] = new Frame($index === 0 ? FrameType::Headers : FrameType::Continuation, $flags, $stream, $piece);
    130                 }
    131
+   132   284x          return $frames;
    133             }
    134
+   135   208x      public static function data(int $stream, string $bytes, bool $endStream): Frame
    136             {
+   137   208x          return new Frame(FrameType::Data, $endStream ? Frame::END_STREAM : 0, $stream, $bytes);
    138             }
    139
+   140   237x      public static function unpad(Frame $frame): string
    141             {
+   142   237x          $payload = $frame->payload;
+   143   237x          $padding = 0;
    144
+   145   237x          if ($frame->has(Frame::PADDED)) {
+   146     1x              $padding = ord($payload[0]);
+   147     1x              $payload = substr($payload, 1);
    148                 }
    149
+   150   237x          if ($frame->type === FrameType::Headers && $frame->has(Frame::PRIORITY)) {
+   151     1x              $payload = substr($payload, 5);
    152                 }
    153
+   154   237x          return substr($payload, 0, strlen($payload) - $padding);
    155             }
    156
+   157   322x      private static function validate(Frame $frame, FrameType $type): void
    158             {
+   159   322x          $length = strlen($frame->payload);
+   160   322x          $connectionLevel = in_array($type, [FrameType::Settings, FrameType::Ping, FrameType::Goaway], true);
    161
+   162   322x          if ($connectionLevel !== ($frame->stream === 0) && $type !== FrameType::WindowUpdate) {
+   163     9x              throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent a %s frame on stream %d', $type->label(), $frame->stream));
    164                 }
    165
+   166   313x          $sizeIsWrong = match ($type) {
+   167   313x              FrameType::Settings => $length % 6 !== 0 || ($frame->has(Frame::ACK) && $length > 0),
+   168   303x              FrameType::Ping => $length !== 8,
+   169   299x              FrameType::WindowUpdate, FrameType::RstStream => $length !== 4,
+   170   283x              FrameType::Goaway => $length < 8,
+   171   277x              FrameType::Headers => $length < ($frame->has(Frame::PADDED) ? 1 : 0) + ($frame->has(Frame::PRIORITY) ? 5 : 0),
+   172   203x              FrameType::Data => $frame->has(Frame::PADDED) && $length < 1,
+   173    15x              default => false,
    174                 };
    175
+   176   313x          if ($type === FrameType::Priority && $length !== 5) {
+   177     4x              throw new ProtocolError(ErrorCode::FrameSizeError, sprintf('the server sent a PRIORITY frame of %d bytes on stream %d', $length, $frame->stream), $frame->stream);
    178                 }
    179
+   180   312x          if ($sizeIsWrong) {
+   181     8x              throw new ProtocolError(ErrorCode::FrameSizeError, sprintf('the server sent a %s frame of %d bytes, a size RFC 9113 does not allow', $type->label(), $length));
    182                 }
    183
+   184   304x          if (($type === FrameType::Data || $type === FrameType::Headers) && $frame->has(Frame::PADDED)) {
+   185     2x              $fixed = 1 + ($type === FrameType::Headers && $frame->has(Frame::PRIORITY) ? 5 : 0);
    186
+   187     2x              if (ord($frame->payload[0]) > $length - $fixed) {
+   188     2x                  throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent a %s frame whose padding is longer than its payload', $type->label()));
    189                     }
    190                 }
    191             }
    192
+   193   131x      private static function uint32(string $bytes): int
    194             {
+   195   131x          return (ord($bytes[0]) << 24) | (ord($bytes[1]) << 16) | (ord($bytes[2]) << 8) | ord($bytes[3]);
    196             }
    197         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
