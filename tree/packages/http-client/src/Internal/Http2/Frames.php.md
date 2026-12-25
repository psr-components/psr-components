[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http2](README.md) / `Frames.php`

# `packages/http-client/src/Internal/Http2/Frames.php`

**100.0%** of lines covered: 71 of 71.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2d2c5090700dd1818fa67ac712929eebdab69bc7/packages/http-client/src/Internal/Http2/Frames.php) at `2d2c509`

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
+    17   266x      public function encode(Frame $frame): string
     18             {
+    19   266x          $length = strlen($frame->payload);
     20
+    21   266x          return pack('CnCCN', $length >> 16, $length & 0xffff, $frame->type->value ?? 0xff, $frame->flags, $frame->stream & 0x7fffffff) . $frame->payload;
     22             }
     23
     24             #[Override]
+    25   275x      public function decode(string $buffer, int &$offset, int $maxFrameSize): ?Frame
     26             {
+    27   275x          $available = strlen($buffer) - $offset;
     28
+    29   275x          if ($available < self::HEADER) {
+    30   219x              return null;
     31                 }
     32
+    33   275x          $length = (ord($buffer[$offset]) << 16) | (ord($buffer[$offset + 1]) << 8) | ord($buffer[$offset + 2]);
     34
+    35   275x          if ($length > $maxFrameSize) {
+    36     3x              throw new ProtocolError(ErrorCode::FrameSizeError, sprintf('the server sent a frame of %d bytes, above the maximum of %d', $length, $maxFrameSize));
     37                 }
     38
+    39   274x          if ($available < self::HEADER + $length) {
+    40     7x              return null;
     41                 }
     42
+    43   273x          $stream = (ord($buffer[$offset + 5]) << 24 | ord($buffer[$offset + 6]) << 16 | ord($buffer[$offset + 7]) << 8 | ord($buffer[$offset + 8])) & 0x7fffffff;
+    44   273x          $frame = new Frame(FrameType::tryFrom(ord($buffer[$offset + 3])), ord($buffer[$offset + 4]), $stream, substr($buffer, $offset + self::HEADER, $length));
+    45   273x          $offset += self::HEADER + $length;
     46
+    47   273x          if ($frame->type instanceof FrameType) {
+    48   271x              self::validate($frame, $frame->type);
     49                 }
     50
+    51   253x          return $frame;
     52             }
     53
     54             /** @param array<int, int> $values */
+    55   253x      public static function settings(array $values, bool $ack = false): Frame
     56             {
+    57   253x          $payload = '';
     58
+    59   253x          foreach ($values as $id => $value) {
+    60   249x              $payload .= pack('nN', $id, $value);
     61                 }
     62
+    63   253x          return new Frame(FrameType::Settings, $ack ? Frame::ACK : 0, 0, $payload);
     64             }
     65
     66             /** @return array<int, int> */
+    67   231x      public static function parseSettings(Frame $frame): array
     68             {
+    69   231x          $values = [];
     70
+    71   231x          foreach (str_split($frame->payload, 6) as $entry) {
+    72    29x              if (strlen($entry) === 6) {
+    73    29x                  $values[(ord($entry[0]) << 8) | ord($entry[1])] = self::uint32(substr($entry, 2));
     74                     }
     75                 }
     76
+    77   231x          return $values;
     78             }
     79
+    80   248x      public static function windowUpdate(int $stream, int $increment): Frame
     81             {
+    82   248x          return new Frame(FrameType::WindowUpdate, 0, $stream, pack('N', $increment & 0x7fffffff));
     83             }
     84
+    85    17x      public static function parseWindowUpdate(Frame $frame): int
     86             {
+    87    17x          return self::uint32($frame->payload) & 0x7fffffff;
     88             }
     89
+    90    57x      public static function rst(int $stream, ErrorCode $code): Frame
     91             {
+    92    57x          return new Frame(FrameType::RstStream, 0, $stream, pack('N', $code->value));
     93             }
     94
+    95    49x      public static function parseRst(Frame $frame): ErrorCode|int
     96             {
+    97    49x          $code = self::uint32($frame->payload);
     98
+    99    49x          return ErrorCode::tryFrom($code) ?? $code;
    100             }
    101
+   102    31x      public static function goaway(int $lastStream, ErrorCode $code, string $debug = ''): Frame
    103             {
+   104    31x          return new Frame(FrameType::Goaway, 0, 0, pack('NN', $lastStream & 0x7fffffff, $code->value) . $debug);
    105             }
    106
    107             /** @return array{int, ErrorCode|int, string} */
+   108    30x      public static function parseGoaway(Frame $frame): array
    109             {
+   110    30x          $code = self::uint32(substr($frame->payload, 4, 4));
    111
+   112    30x          return [self::uint32($frame->payload) & 0x7fffffff, ErrorCode::tryFrom($code) ?? $code, substr($frame->payload, 8)];
    113             }
    114
+   115     8x      public static function ping(string $opaque, bool $ack): Frame
    116             {
+   117     8x          return new Frame(FrameType::Ping, $ack ? Frame::ACK : 0, 0, $opaque);
    118             }
    119
    120             /** @return list<Frame> */
+   121   237x      public static function headers(int $stream, string $block, bool $endStream, int $maxFrameSize): array
    122             {
+   123   237x          $pieces = $block === '' ? [''] : str_split($block, max(1, $maxFrameSize));
+   124   237x          $last = count($pieces) - 1;
+   125   237x          $frames = [];
    126
+   127   237x          foreach ($pieces as $index => $piece) {
+   128   237x              $flags = ($index === 0 && $endStream ? Frame::END_STREAM : 0) | ($index === $last ? Frame::END_HEADERS : 0);
+   129   237x              $frames[] = new Frame($index === 0 ? FrameType::Headers : FrameType::Continuation, $flags, $stream, $piece);
    130                 }
    131
+   132   237x          return $frames;
    133             }
    134
+   135   173x      public static function data(int $stream, string $bytes, bool $endStream): Frame
    136             {
+   137   173x          return new Frame(FrameType::Data, $endStream ? Frame::END_STREAM : 0, $stream, $bytes);
    138             }
    139
+   140   205x      public static function unpad(Frame $frame): string
    141             {
+   142   205x          $payload = $frame->payload;
+   143   205x          $padding = 0;
    144
+   145   205x          if ($frame->has(Frame::PADDED)) {
+   146     1x              $padding = ord($payload[0]);
+   147     1x              $payload = substr($payload, 1);
    148                 }
    149
+   150   205x          if ($frame->type === FrameType::Headers && $frame->has(Frame::PRIORITY)) {
+   151     1x              $payload = substr($payload, 5);
    152                 }
    153
+   154   205x          return substr($payload, 0, strlen($payload) - $padding);
    155             }
    156
+   157   271x      private static function validate(Frame $frame, FrameType $type): void
    158             {
+   159   271x          $length = strlen($frame->payload);
+   160   271x          $connectionLevel = in_array($type, [FrameType::Settings, FrameType::Ping, FrameType::Goaway], true);
    161
+   162   271x          if ($connectionLevel !== ($frame->stream === 0) && $type !== FrameType::WindowUpdate) {
+   163     9x              throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent a %s frame on stream %d', $type->label(), $frame->stream));
    164                 }
    165
+   166   262x          $sizeIsWrong = match ($type) {
+   167   262x              FrameType::Settings => $length % 6 !== 0 || ($frame->has(Frame::ACK) && $length > 0),
+   168   256x              FrameType::Ping => $length !== 8,
+   169   252x              FrameType::WindowUpdate, FrameType::RstStream => $length !== 4,
+   170   244x              FrameType::Goaway => $length < 8,
+   171   240x              FrameType::Headers => $length < ($frame->has(Frame::PADDED) ? 1 : 0) + ($frame->has(Frame::PRIORITY) ? 5 : 0),
+   172   179x              FrameType::Data => $frame->has(Frame::PADDED) && $length < 1,
+   173    15x              default => false,
    174                 };
    175
+   176   262x          if ($type === FrameType::Priority && $length !== 5) {
+   177     4x              throw new ProtocolError(ErrorCode::FrameSizeError, sprintf('the server sent a PRIORITY frame of %d bytes on stream %d', $length, $frame->stream), $frame->stream);
    178                 }
    179
+   180   261x          if ($sizeIsWrong) {
+   181     8x              throw new ProtocolError(ErrorCode::FrameSizeError, sprintf('the server sent a %s frame of %d bytes, a size RFC 9113 does not allow', $type->label(), $length));
    182                 }
    183
+   184   253x          if (($type === FrameType::Data || $type === FrameType::Headers) && $frame->has(Frame::PADDED)) {
+   185     2x              $fixed = 1 + ($type === FrameType::Headers && $frame->has(Frame::PRIORITY) ? 5 : 0);
    186
+   187     2x              if (ord($frame->payload[0]) > $length - $fixed) {
+   188     2x                  throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent a %s frame whose padding is longer than its payload', $type->label()));
    189                     }
    190                 }
    191             }
    192
+   193    99x      private static function uint32(string $bytes): int
    194             {
+   195    99x          return (ord($bytes[0]) << 24) | (ord($bytes[1]) << 16) | (ord($bytes[2]) << 8) | ord($bytes[3]);
    196             }
    197         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
