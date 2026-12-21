[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Http2](../README.md) / [Hpack](README.md) / `Primitives.php`

# `packages/http-client/src/Internal/Http2/Hpack/Primitives.php`

**100.0%** of lines covered: 42 of 42.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-client/src/Internal/Http2/Hpack/Primitives.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Http2\Hpack;
      6
      7         use PsrComponents\Http\Client\Internal\Http2\ErrorCode;
      8         use PsrComponents\Http\Client\Internal\Http2\ProtocolError;
      9
     10         /**
     11          * @internal
     12          */
     13         final class Primitives
     14         {
     15             private const int MAX_INTEGER = 0x7fffffff;
     16
+    17   233x      public static function integer(int $value, int $prefixBits, int $flags): string
     18             {
+    19   233x          $max = (1 << $prefixBits) - 1;
     20
+    21   233x          if ($value < $max) {
+    22   231x              return chr(($flags | $value) & 0xff);
     23                 }
     24
+    25    13x          $out = chr(($flags | $max) & 0xff);
+    26    13x          $value -= $max;
     27
+    28    13x          while ($value >= 128) {
+    29     7x              $out .= chr(($value & 0x7f) | 0x80);
+    30     7x              $value >>= 7;
     31                 }
     32
+    33    13x          return $out . chr($value & 0x7f);
     34             }
     35
+    36   212x      public static function readInteger(string $block, int &$offset, int $prefixBits): int
     37             {
+    38   212x          if ($offset >= strlen($block)) {
+    39     1x              throw self::truncated();
     40                 }
     41
+    42   211x          $max = (1 << $prefixBits) - 1;
+    43   211x          $value = ord($block[$offset++]) & $max;
     44
+    45   211x          if ($value < $max) {
+    46   204x              return $value;
     47                 }
     48
+    49    16x          for ($shift = 0; ; $shift += 7) {
+    50    16x              if ($offset >= strlen($block)) {
+    51     1x                  throw self::truncated();
     52                     }
     53
+    54    16x              if ($shift > 28) {
+    55     1x                  throw new ProtocolError(ErrorCode::CompressionError, 'the HPACK block holds an integer encoded in too many bytes');
     56                     }
     57
+    58    16x              $byte = ord($block[$offset++]);
+    59    16x              $value += ($byte & 0x7f) << $shift;
     60
+    61    16x              if ($value > self::MAX_INTEGER) {
+    62     1x                  throw new ProtocolError(ErrorCode::CompressionError, 'the HPACK block holds an integer larger than 2^31 - 1');
     63                     }
     64
+    65    16x              if (($byte & 0x80) === 0) {
+    66    13x                  return $value;
     67                     }
     68                 }
     69             }
     70
+    71   226x      public static function string(string $value): string
     72             {
+    73   226x          $coded = Huffman::length($value);
     74
+    75   226x          if ($coded < strlen($value)) {
+    76   225x              return self::integer($coded, 7, 0x80) . Huffman::encode($value);
     77                 }
     78
+    79   126x          return self::integer(strlen($value), 7, 0) . $value;
     80             }
     81
+    82   130x      public static function readString(string $block, int &$offset, int $maxLength): string
     83             {
+    84   130x          $huffman = $offset < strlen($block) && (ord($block[$offset]) & 0x80) !== 0;
+    85   130x          $length = self::readInteger($block, $offset, 7);
     86
+    87   130x          if ($length > strlen($block) - $offset) {
+    88     2x              throw self::truncated();
     89                 }
     90
+    91   128x          $raw = substr($block, $offset, $length);
+    92   128x          $offset += $length;
     93
+    94   128x          if ($huffman) {
+    95   111x              return Huffman::decode($raw, $maxLength);
     96                 }
     97
+    98   105x          if ($length > $maxLength) {
+    99     1x              throw new ProtocolError(ErrorCode::CompressionError, sprintf('the HPACK block holds a string longer than %d bytes', $maxLength));
    100                 }
    101
+   102   104x          return $raw;
    103             }
    104
+   105     4x      private static function truncated(): ProtocolError
    106             {
+   107     4x          return new ProtocolError(ErrorCode::CompressionError, 'the HPACK block ends in the middle of a field');
    108             }
    109         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
