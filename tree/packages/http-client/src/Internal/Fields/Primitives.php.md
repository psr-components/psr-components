[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Fields](README.md) / `Primitives.php`

# `packages/http-client/src/Internal/Fields/Primitives.php`

**100.0%** of lines covered: 42 of 42.

[View on GitHub](https://github.com/psr-components/psr-components/blob/393411d837da80d38563b9da83da764e48798f13/packages/http-client/src/Internal/Fields/Primitives.php) at `393411d`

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
+    14   718x      public static function integer(int $value, int $prefixBits, int $flags): string
     15             {
+    16   718x          $max = (1 << $prefixBits) - 1;
     17
+    18   718x          if ($value < $max) {
+    19   683x              return chr(($flags | $value) & 0xff);
     20                 }
     21
+    22   244x          $out = chr(($flags | $max) & 0xff);
+    23   244x          $value -= $max;
     24
+    25   244x          while ($value >= 128) {
+    26    15x              $out .= chr(($value & 0x7f) | 0x80);
+    27    15x              $value >>= 7;
     28                 }
     29
+    30   244x          return $out . chr($value & 0x7f);
     31             }
     32
+    33   678x      public static function readInteger(string $block, int &$offset, int $prefixBits): int
     34             {
+    35   678x          if ($offset >= strlen($block)) {
+    36     3x              throw self::cut('an integer');
     37                 }
     38
+    39   677x          $max = (1 << $prefixBits) - 1;
+    40   677x          $value = ord($block[$offset++]) & $max;
     41
+    42   677x          if ($value < $max) {
+    43   664x              return $value;
     44                 }
     45
+    46   190x          for ($shift = 0; ; $shift += 7) {
+    47   190x              if ($offset >= strlen($block)) {
+    48     2x                  throw self::cut('an integer');
     49                     }
     50
+    51   189x              if ($shift > 28) {
+    52     2x                  throw new EncodingError('an integer is encoded in too many bytes');
     53                     }
     54
+    55   189x              $byte = ord($block[$offset++]);
+    56   189x              $value += ($byte & 0x7f) << $shift;
     57
+    58   189x              if ($value > self::MAX_INTEGER) {
+    59     4x                  throw new EncodingError('an integer is larger than 2^31 - 1');
     60                     }
     61
+    62   189x              if (($byte & 0x80) === 0) {
+    63   182x                  return $value;
     64                     }
     65                 }
     66             }
     67
+    68   615x      public static function string(string $value, int $prefixBits = 7, int $flags = 0): string
     69             {
+    70   615x          $coded = Huffman::length($value);
     71
+    72   615x          if ($coded < strlen($value)) {
+    73   602x              return self::integer($coded, $prefixBits, $flags | (1 << $prefixBits)) . Huffman::encode($value);
     74                 }
     75
+    76   229x          return self::integer(strlen($value), $prefixBits, $flags) . $value;
     77             }
     78
+    79   343x      public static function readString(string $block, int &$offset, int $maxLength, int $prefixBits = 7): string
     80             {
+    81   343x          $huffman = $offset < strlen($block) && (ord($block[$offset]) & (1 << $prefixBits)) !== 0;
+    82   343x          $length = self::readInteger($block, $offset, $prefixBits);
     83
+    84   343x          if ($length > strlen($block) - $offset) {
+    85     7x              throw self::cut('a string');
     86                 }
     87
+    88   336x          $raw = substr($block, $offset, $length);
+    89   336x          $offset += $length;
     90
+    91   336x          if ($huffman) {
+    92   287x              return Huffman::decode($raw, $maxLength);
     93                 }
     94
+    95   192x          if ($length > $maxLength) {
+    96     4x              throw new EncodingError(sprintf('a string is longer than %d bytes', $maxLength), true);
     97                 }
     98
+    99   188x          return $raw;
    100             }
    101
+   102    11x      private static function cut(string $what): EncodingError
    103             {
+   104    11x          return new EncodingError($what . ' is cut short');
    105             }
    106         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
