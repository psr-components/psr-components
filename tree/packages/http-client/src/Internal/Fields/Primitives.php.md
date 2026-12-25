[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Fields](README.md) / `Primitives.php`

# `packages/http-client/src/Internal/Fields/Primitives.php`

**100.0%** of lines covered: 42 of 42.

[View on GitHub](https://github.com/psr-components/psr-components/blob/715b9508118504c29e845c67e083abcbbdbef31f/packages/http-client/src/Internal/Fields/Primitives.php) at `715b950`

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
+    14   702x      public static function integer(int $value, int $prefixBits, int $flags): string
     15             {
+    16   702x          $max = (1 << $prefixBits) - 1;
     17
+    18   702x          if ($value < $max) {
+    19   667x              return chr(($flags | $value) & 0xff);
     20                 }
     21
+    22   239x          $out = chr(($flags | $max) & 0xff);
+    23   239x          $value -= $max;
     24
+    25   239x          while ($value >= 128) {
+    26    15x              $out .= chr(($value & 0x7f) | 0x80);
+    27    15x              $value >>= 7;
     28                 }
     29
+    30   239x          return $out . chr($value & 0x7f);
     31             }
     32
+    33   662x      public static function readInteger(string $block, int &$offset, int $prefixBits): int
     34             {
+    35   662x          if ($offset >= strlen($block)) {
+    36     3x              throw self::cut('an integer');
     37                 }
     38
+    39   661x          $max = (1 << $prefixBits) - 1;
+    40   661x          $value = ord($block[$offset++]) & $max;
     41
+    42   661x          if ($value < $max) {
+    43   648x              return $value;
     44                 }
     45
+    46   189x          for ($shift = 0; ; $shift += 7) {
+    47   189x              if ($offset >= strlen($block)) {
+    48     2x                  throw self::cut('an integer');
     49                     }
     50
+    51   188x              if ($shift > 28) {
+    52     2x                  throw new EncodingError('an integer is encoded in too many bytes');
     53                     }
     54
+    55   188x              $byte = ord($block[$offset++]);
+    56   188x              $value += ($byte & 0x7f) << $shift;
     57
+    58   188x              if ($value > self::MAX_INTEGER) {
+    59     4x                  throw new EncodingError('an integer is larger than 2^31 - 1');
     60                     }
     61
+    62   188x              if (($byte & 0x80) === 0) {
+    63   181x                  return $value;
     64                     }
     65                 }
     66             }
     67
+    68   599x      public static function string(string $value, int $prefixBits = 7, int $flags = 0): string
     69             {
+    70   599x          $coded = Huffman::length($value);
     71
+    72   599x          if ($coded < strlen($value)) {
+    73   586x              return self::integer($coded, $prefixBits, $flags | (1 << $prefixBits)) . Huffman::encode($value);
     74                 }
     75
+    76   221x          return self::integer(strlen($value), $prefixBits, $flags) . $value;
     77             }
     78
+    79   333x      public static function readString(string $block, int &$offset, int $maxLength, int $prefixBits = 7): string
     80             {
+    81   333x          $huffman = $offset < strlen($block) && (ord($block[$offset]) & (1 << $prefixBits)) !== 0;
+    82   333x          $length = self::readInteger($block, $offset, $prefixBits);
     83
+    84   333x          if ($length > strlen($block) - $offset) {
+    85     7x              throw self::cut('a string');
     86                 }
     87
+    88   326x          $raw = substr($block, $offset, $length);
+    89   326x          $offset += $length;
     90
+    91   326x          if ($huffman) {
+    92   279x              return Huffman::decode($raw, $maxLength);
     93                 }
     94
+    95   184x          if ($length > $maxLength) {
+    96     4x              throw new EncodingError(sprintf('a string is longer than %d bytes', $maxLength), true);
     97                 }
     98
+    99   180x          return $raw;
    100             }
    101
+   102    11x      private static function cut(string $what): EncodingError
    103             {
+   104    11x          return new EncodingError($what . ' is cut short');
    105             }
    106         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
