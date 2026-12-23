[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Fields](README.md) / `Huffman.php`

# `packages/http-client/src/Internal/Fields/Huffman.php`

**100.0%** of lines covered: 81 of 81.

[View on GitHub](https://github.com/psr-components/psr-components/blob/32115b2c8fe3ea067918e52286d43bf55a425069/packages/http-client/src/Internal/Fields/Huffman.php) at `32115b2`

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
     10         final class Huffman
     11         {
     12             private const int EOS_CODE = 0x3fffffff;
     13
     14             private const int EOS_LENGTH = 30;
     15
     16             private const array CODES = [
     17                 0x1ff8, 0x7fffd8, 0xfffffe2, 0xfffffe3, 0xfffffe4, 0xfffffe5, 0xfffffe6, 0xfffffe7,
     18                 0xfffffe8, 0xffffea, 0x3ffffffc, 0xfffffe9, 0xfffffea, 0x3ffffffd, 0xfffffeb, 0xfffffec,
     19                 0xfffffed, 0xfffffee, 0xfffffef, 0xffffff0, 0xffffff1, 0xffffff2, 0x3ffffffe, 0xffffff3,
     20                 0xffffff4, 0xffffff5, 0xffffff6, 0xffffff7, 0xffffff8, 0xffffff9, 0xffffffa, 0xffffffb,
     21                 0x14, 0x3f8, 0x3f9, 0xffa, 0x1ff9, 0x15, 0xf8, 0x7fa,
     22                 0x3fa, 0x3fb, 0xf9, 0x7fb, 0xfa, 0x16, 0x17, 0x18,
     23                 0x0, 0x1, 0x2, 0x19, 0x1a, 0x1b, 0x1c, 0x1d,
     24                 0x1e, 0x1f, 0x5c, 0xfb, 0x7ffc, 0x20, 0xffb, 0x3fc,
     25                 0x1ffa, 0x21, 0x5d, 0x5e, 0x5f, 0x60, 0x61, 0x62,
     26                 0x63, 0x64, 0x65, 0x66, 0x67, 0x68, 0x69, 0x6a,
     27                 0x6b, 0x6c, 0x6d, 0x6e, 0x6f, 0x70, 0x71, 0x72,
     28                 0xfc, 0x73, 0xfd, 0x1ffb, 0x7fff0, 0x1ffc, 0x3ffc, 0x22,
     29                 0x7ffd, 0x3, 0x23, 0x4, 0x24, 0x5, 0x25, 0x26,
     30                 0x27, 0x6, 0x74, 0x75, 0x28, 0x29, 0x2a, 0x7,
     31                 0x2b, 0x76, 0x2c, 0x8, 0x9, 0x2d, 0x77, 0x78,
     32                 0x79, 0x7a, 0x7b, 0x7ffe, 0x7fc, 0x3ffd, 0x1ffd, 0xffffffc,
     33                 0xfffe6, 0x3fffd2, 0xfffe7, 0xfffe8, 0x3fffd3, 0x3fffd4, 0x3fffd5, 0x7fffd9,
     34                 0x3fffd6, 0x7fffda, 0x7fffdb, 0x7fffdc, 0x7fffdd, 0x7fffde, 0xffffeb, 0x7fffdf,
     35                 0xffffec, 0xffffed, 0x3fffd7, 0x7fffe0, 0xffffee, 0x7fffe1, 0x7fffe2, 0x7fffe3,
     36                 0x7fffe4, 0x1fffdc, 0x3fffd8, 0x7fffe5, 0x3fffd9, 0x7fffe6, 0x7fffe7, 0xffffef,
     37                 0x3fffda, 0x1fffdd, 0xfffe9, 0x3fffdb, 0x3fffdc, 0x7fffe8, 0x7fffe9, 0x1fffde,
     38                 0x7fffea, 0x3fffdd, 0x3fffde, 0xfffff0, 0x1fffdf, 0x3fffdf, 0x7fffeb, 0x7fffec,
     39                 0x1fffe0, 0x1fffe1, 0x3fffe0, 0x1fffe2, 0x7fffed, 0x3fffe1, 0x7fffee, 0x7fffef,
     40                 0xfffea, 0x3fffe2, 0x3fffe3, 0x3fffe4, 0x7ffff0, 0x3fffe5, 0x3fffe6, 0x7ffff1,
     41                 0x3ffffe0, 0x3ffffe1, 0xfffeb, 0x7fff1, 0x3fffe7, 0x7ffff2, 0x3fffe8, 0x1ffffec,
     42                 0x3ffffe2, 0x3ffffe3, 0x3ffffe4, 0x7ffffde, 0x7ffffdf, 0x3ffffe5, 0xfffff1, 0x1ffffed,
     43                 0x7fff2, 0x1fffe3, 0x3ffffe6, 0x7ffffe0, 0x7ffffe1, 0x3ffffe7, 0x7ffffe2, 0xfffff2,
     44                 0x1fffe4, 0x1fffe5, 0x3ffffe8, 0x3ffffe9, 0xffffffd, 0x7ffffe3, 0x7ffffe4, 0x7ffffe5,
     45                 0xfffec, 0xfffff3, 0xfffed, 0x1fffe6, 0x3fffe9, 0x1fffe7, 0x1fffe8, 0x7ffff3,
     46                 0x3fffea, 0x3fffeb, 0x1ffffee, 0x1ffffef, 0xfffff4, 0xfffff5, 0x3ffffea, 0x7ffff4,
     47                 0x3ffffeb, 0x7ffffe6, 0x3ffffec, 0x3ffffed, 0x7ffffe7, 0x7ffffe8, 0x7ffffe9, 0x7ffffea,
     48                 0x7ffffeb, 0xffffffe, 0x7ffffec, 0x7ffffed, 0x7ffffee, 0x7ffffef, 0x7fffff0, 0x3ffffee,
     49             ];
     50
     51             private const array LENGTHS = [
     52                 13, 23, 28, 28, 28, 28, 28, 28, 28, 24, 30, 28, 28, 30, 28, 28,
     53                 28, 28, 28, 28, 28, 28, 30, 28, 28, 28, 28, 28, 28, 28, 28, 28,
     54                 6, 10, 10, 12, 13, 6, 8, 11, 10, 10, 8, 11, 8, 6, 6, 6,
     55                 5, 5, 5, 6, 6, 6, 6, 6, 6, 6, 7, 8, 15, 6, 12, 10,
     56                 13, 6, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7,
     57                 7, 7, 7, 7, 7, 7, 7, 7, 8, 7, 8, 13, 19, 13, 14, 6,
     58                 15, 5, 6, 5, 6, 5, 6, 6, 6, 5, 7, 7, 6, 6, 6, 5,
     59                 6, 7, 6, 5, 5, 6, 7, 7, 7, 7, 7, 15, 11, 14, 13, 28,
     60                 20, 22, 20, 20, 22, 22, 22, 23, 22, 23, 23, 23, 23, 23, 24, 23,
     61                 24, 24, 22, 23, 24, 23, 23, 23, 23, 21, 22, 23, 22, 23, 23, 24,
     62                 22, 21, 20, 22, 22, 23, 23, 21, 23, 22, 22, 24, 21, 22, 23, 23,
     63                 21, 21, 22, 21, 23, 22, 23, 23, 20, 22, 22, 22, 23, 22, 22, 23,
     64                 26, 26, 20, 19, 22, 23, 22, 25, 26, 26, 26, 27, 27, 26, 24, 25,
     65                 19, 21, 26, 27, 27, 26, 27, 24, 21, 21, 26, 26, 28, 27, 27, 27,
     66                 20, 24, 20, 21, 22, 21, 21, 23, 22, 22, 25, 25, 24, 24, 26, 23,
     67                 26, 27, 26, 26, 27, 27, 27, 27, 27, 28, 27, 27, 27, 27, 27, 26,
     68             ];
     69
     70             /** @var list<list<int>>|null */
     71             private static ?array $steps = null;
     72
     73             /** @var array<int, true>|null */
     74             private static ?array $accepting = null;
     75
+    76   556x      public static function encode(string $bytes): string
     77             {
+    78   556x          $out = '';
+    79   556x          $bits = 0;
+    80   556x          $count = 0;
+    81   556x          $length = strlen($bytes);
     82
+    83   556x          for ($i = 0; $i < $length; ++$i) {
+    84   556x              $byte = ord($bytes[$i]);
+    85   556x              $bits = ($bits << self::LENGTHS[$byte]) | self::CODES[$byte];
+    86   556x              $count += self::LENGTHS[$byte];
     87
+    88   556x              while ($count >= 8) {
+    89   556x                  $count -= 8;
+    90   556x                  $out .= chr(($bits >> $count) & 0xff);
     91                     }
     92
+    93   556x              $bits &= (1 << $count) - 1;
     94                 }
     95
+    96   556x          if ($count > 0) {
+    97   551x              $out .= chr((($bits << (8 - $count)) | ((1 << (8 - $count)) - 1)) & 0xff);
     98                 }
     99
+   100   556x          return $out;
    101             }
    102
+   103   567x      public static function length(string $bytes): int
    104             {
+   105   567x          $bits = 0;
+   106   567x          $length = strlen($bytes);
    107
+   108   567x          for ($i = 0; $i < $length; ++$i) {
+   109   563x              $bits += self::LENGTHS[ord($bytes[$i])];
    110                 }
    111
+   112   567x          return intdiv($bits + 7, 8);
    113             }
    114
+   115   281x      public static function decode(string $bytes, int $maxLength): string
    116             {
+   117   281x          $steps = self::steps();
+   118   281x          $out = '';
+   119   281x          $produced = 0;
+   120   281x          $state = 0;
+   121   281x          $length = strlen($bytes);
    122
+   123   281x          for ($i = 0; $i < $length; ++$i) {
+   124   281x              $byte = ord($bytes[$i]);
    125
+   126   281x              foreach ([$byte >> 4, $byte & 0x0f] as $nibble) {
+   127   281x                  $step = $steps[$state][$nibble];
    128
+   129   281x                  if ($step < 0) {
+   130     2x                      throw new EncodingError('a Huffman string contains the end-of-string symbol');
    131                         }
    132
+   133   281x                  $state = $step & 0xffff;
+   134   281x                  $symbol = $step >> 16;
    135
+   136   281x                  if ($symbol > 0) {
+   137   278x                      if (++$produced > $maxLength) {
+   138     3x                          throw new EncodingError(sprintf('a Huffman string is longer than %d bytes', $maxLength), true);
    139                             }
    140
+   141   278x                      $out .= chr(($symbol - 1) & 0xff);
    142                         }
    143                     }
    144                 }
    145
+   146   276x          if (!isset(self::$accepting[$state])) {
+   147     4x              throw new EncodingError('a Huffman string has invalid padding');
    148                 }
    149
+   150   272x          return $out;
    151             }
    152
    153             /** @return list<list<int>> */
+   154   281x      private static function steps(): array
    155             {
+   156   281x          if (self::$steps !== null) {
+   157   281x              return self::$steps;
    158                 }
    159
+   160     1x          $child = [];
+   161     1x          $leaf = [-1];
    162
+   163     1x          foreach ([...self::CODES, self::EOS_CODE] as $symbol => $code) {
+   164     1x              $length = $symbol === 256 ? self::EOS_LENGTH : self::LENGTHS[$symbol];
+   165     1x              $node = 0;
    166
+   167     1x              for ($bit = $length - 1; $bit >= 0; --$bit) {
+   168     1x                  $edge = $node * 2 + (($code >> $bit) & 1);
    169
+   170     1x                  if (!isset($child[$edge])) {
+   171     1x                      $child[$edge] = count($leaf);
+   172     1x                      $leaf[] = -1;
    173                         }
    174
+   175     1x                  $node = $child[$edge];
    176                     }
    177
+   178     1x              $leaf[$node] = $symbol;
    179                 }
    180
+   181     1x          $accepting = [0 => true];
+   182     1x          $node = 0;
    183
+   184     1x          for ($depth = 1; $depth <= 7; ++$depth) {
+   185     1x              $node = $child[$node * 2 + 1] ?? 0;
+   186     1x              $accepting[$node] = true;
    187                 }
    188
+   189     1x          $steps = [];
    190
+   191     1x          foreach ($leaf as $index => $symbolAt) {
+   192     1x              if ($symbolAt !== -1) {
+   193     1x                  $steps[] = [];
    194
+   195     1x                  continue;
    196                     }
    197
+   198     1x              $row = [];
    199
+   200     1x              for ($nibble = 0; $nibble < 16; ++$nibble) {
+   201     1x                  $node = $index;
+   202     1x                  $emitted = 0;
    203
+   204     1x                  for ($bit = 3; $bit >= 0; --$bit) {
+   205     1x                      $node = $child[$node * 2 + (($nibble >> $bit) & 1)] ?? 0;
+   206     1x                      $symbol = $leaf[$node] ?? -1;
    207
+   208     1x                      if ($symbol === 256) {
+   209     1x                          $emitted = -1;
    210
+   211     1x                          break;
    212                             }
    213
+   214     1x                      if ($symbol !== -1) {
+   215     1x                          $emitted = $symbol + 1;
+   216     1x                          $node = 0;
    217                             }
    218                         }
    219
+   220     1x                  $row[] = $emitted < 0 ? -1 : ($emitted << 16) | $node;
    221                     }
    222
+   223     1x              $steps[] = $row;
    224                 }
    225
+   226     1x          self::$accepting = $accepting;
    227
+   228     1x          return self::$steps = $steps;
    229             }
    230         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
