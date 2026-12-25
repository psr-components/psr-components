[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Fields](README.md) / `Primitives.php`

# `packages/http-client/src/Internal/Fields/Primitives.php`

**100.0%** of lines covered: 42 of 42.

[View on GitHub](https://github.com/psr-components/psr-components/blob/e0a16b11aeaeaf92954cc37583981416bd5b5799/packages/http-client/src/Internal/Fields/Primitives.php) at `e0a16b1`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | added | 100.0% | [#56 feat\(http-client\): HTTP/3 with Http3::Only](https://github.com/psr-components/psr-components/pull/56) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Fields;
      6
      7         /**
      8          * @internal
      9          */
     10         final class Primitives
     11         {
     12             private const int MAX_INTEGER = 0x7fffffff;
     13
+    14   673x      public static function integer(int $value, int $prefixBits, int $flags): string
     15             {
+    16   673x          $max = (1 << $prefixBits) - 1;
     17
+    18   673x          if ($value < $max) {
+    19   638x              return chr(($flags | $value) & 0xff);
     20                 }
     21
+    22   227x          $out = chr(($flags | $max) & 0xff);
+    23   227x          $value -= $max;
     24
+    25   227x          while ($value >= 128) {
+    26    15x              $out .= chr(($value & 0x7f) | 0x80);
+    27    15x              $value >>= 7;
     28                 }
     29
+    30   227x          return $out . chr($value & 0x7f);
     31             }
     32
+    33   638x      public static function readInteger(string $block, int &$offset, int $prefixBits): int
     34             {
+    35   638x          if ($offset >= strlen($block)) {
+    36     3x              throw self::cut('an integer');
     37                 }
     38
+    39   637x          $max = (1 << $prefixBits) - 1;
+    40   637x          $value = ord($block[$offset++]) & $max;
     41
+    42   637x          if ($value < $max) {
+    43   624x              return $value;
     44                 }
     45
+    46   184x          for ($shift = 0; ; $shift += 7) {
+    47   184x              if ($offset >= strlen($block)) {
+    48     2x                  throw self::cut('an integer');
     49                     }
     50
+    51   183x              if ($shift > 28) {
+    52     2x                  throw new EncodingError('an integer is encoded in too many bytes');
     53                     }
     54
+    55   183x              $byte = ord($block[$offset++]);
+    56   183x              $value += ($byte & 0x7f) << $shift;
     57
+    58   183x              if ($value > self::MAX_INTEGER) {
+    59     4x                  throw new EncodingError('an integer is larger than 2^31 - 1');
     60                     }
     61
+    62   183x              if (($byte & 0x80) === 0) {
+    63   176x                  return $value;
     64                     }
     65                 }
     66             }
     67
+    68   570x      public static function string(string $value, int $prefixBits = 7, int $flags = 0): string
     69             {
+    70   570x          $coded = Huffman::length($value);
     71
+    72   570x          if ($coded < strlen($value)) {
+    73   557x              return self::integer($coded, $prefixBits, $flags | (1 << $prefixBits)) . Huffman::encode($value);
     74                 }
     75
+    76   211x          return self::integer(strlen($value), $prefixBits, $flags) . $value;
     77             }
     78
+    79   325x      public static function readString(string $block, int &$offset, int $maxLength, int $prefixBits = 7): string
     80             {
+    81   325x          $huffman = $offset < strlen($block) && (ord($block[$offset]) & (1 << $prefixBits)) !== 0;
+    82   325x          $length = self::readInteger($block, $offset, $prefixBits);
     83
+    84   325x          if ($length > strlen($block) - $offset) {
+    85     7x              throw self::cut('a string');
     86                 }
     87
+    88   318x          $raw = substr($block, $offset, $length);
+    89   318x          $offset += $length;
     90
+    91   318x          if ($huffman) {
+    92   272x              return Huffman::decode($raw, $maxLength);
     93                 }
     94
+    95   179x          if ($length > $maxLength) {
+    96     4x              throw new EncodingError(sprintf('a string is longer than %d bytes', $maxLength), true);
     97                 }
     98
+    99   175x          return $raw;
    100             }
    101
+   102    11x      private static function cut(string $what): EncodingError
    103             {
+   104    11x          return new EncodingError($what . ' is cut short');
    105             }
    106         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
