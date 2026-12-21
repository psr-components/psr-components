[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Http2](../README.md) / [Hpack](README.md) / `Huffman.php`

# `packages/http-client/src/Internal/Http2/Hpack/Huffman.php`

**100.0%** of lines covered: 81 of 81.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-client/src/Internal/Http2/Hpack/Huffman.php) at `dafbbc2`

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
     13         final class Huffman
     14         {
     15             private const int EOS_CODE = 0x3fffffff;
     16
     17             private const int EOS_LENGTH = 30;
     18
     19             private const array CODES = [
     20                 0x1ff8, 0x7fffd8, 0xfffffe2, 0xfffffe3, 0xfffffe4, 0xfffffe5, 0xfffffe6, 0xfffffe7,
     21                 0xfffffe8, 0xffffea, 0x3ffffffc, 0xfffffe9, 0xfffffea, 0x3ffffffd, 0xfffffeb, 0xfffffec,
     22                 0xfffffed, 0xfffffee, 0xfffffef, 0xffffff0, 0xffffff1, 0xffffff2, 0x3ffffffe, 0xffffff3,
     23                 0xffffff4, 0xffffff5, 0xffffff6, 0xffffff7, 0xffffff8, 0xffffff9, 0xffffffa, 0xffffffb,
     24                 0x14, 0x3f8, 0x3f9, 0xffa, 0x1ff9, 0x15, 0xf8, 0x7fa,
     25                 0x3fa, 0x3fb, 0xf9, 0x7fb, 0xfa, 0x16, 0x17, 0x18,
     26                 0x0, 0x1, 0x2, 0x19, 0x1a, 0x1b, 0x1c, 0x1d,
     27                 0x1e, 0x1f, 0x5c, 0xfb, 0x7ffc, 0x20, 0xffb, 0x3fc,
     28                 0x1ffa, 0x21, 0x5d, 0x5e, 0x5f, 0x60, 0x61, 0x62,
     29                 0x63, 0x64, 0x65, 0x66, 0x67, 0x68, 0x69, 0x6a,
     30                 0x6b, 0x6c, 0x6d, 0x6e, 0x6f, 0x70, 0x71, 0x72,
     31                 0xfc, 0x73, 0xfd, 0x1ffb, 0x7fff0, 0x1ffc, 0x3ffc, 0x22,
     32                 0x7ffd, 0x3, 0x23, 0x4, 0x24, 0x5, 0x25, 0x26,
     33                 0x27, 0x6, 0x74, 0x75, 0x28, 0x29, 0x2a, 0x7,
     34                 0x2b, 0x76, 0x2c, 0x8, 0x9, 0x2d, 0x77, 0x78,
     35                 0x79, 0x7a, 0x7b, 0x7ffe, 0x7fc, 0x3ffd, 0x1ffd, 0xffffffc,
     36                 0xfffe6, 0x3fffd2, 0xfffe7, 0xfffe8, 0x3fffd3, 0x3fffd4, 0x3fffd5, 0x7fffd9,
     37                 0x3fffd6, 0x7fffda, 0x7fffdb, 0x7fffdc, 0x7fffdd, 0x7fffde, 0xffffeb, 0x7fffdf,
     38                 0xffffec, 0xffffed, 0x3fffd7, 0x7fffe0, 0xffffee, 0x7fffe1, 0x7fffe2, 0x7fffe3,
     39                 0x7fffe4, 0x1fffdc, 0x3fffd8, 0x7fffe5, 0x3fffd9, 0x7fffe6, 0x7fffe7, 0xffffef,
     40                 0x3fffda, 0x1fffdd, 0xfffe9, 0x3fffdb, 0x3fffdc, 0x7fffe8, 0x7fffe9, 0x1fffde,
     41                 0x7fffea, 0x3fffdd, 0x3fffde, 0xfffff0, 0x1fffdf, 0x3fffdf, 0x7fffeb, 0x7fffec,
     42                 0x1fffe0, 0x1fffe1, 0x3fffe0, 0x1fffe2, 0x7fffed, 0x3fffe1, 0x7fffee, 0x7fffef,
     43                 0xfffea, 0x3fffe2, 0x3fffe3, 0x3fffe4, 0x7ffff0, 0x3fffe5, 0x3fffe6, 0x7ffff1,
     44                 0x3ffffe0, 0x3ffffe1, 0xfffeb, 0x7fff1, 0x3fffe7, 0x7ffff2, 0x3fffe8, 0x1ffffec,
     45                 0x3ffffe2, 0x3ffffe3, 0x3ffffe4, 0x7ffffde, 0x7ffffdf, 0x3ffffe5, 0xfffff1, 0x1ffffed,
     46                 0x7fff2, 0x1fffe3, 0x3ffffe6, 0x7ffffe0, 0x7ffffe1, 0x3ffffe7, 0x7ffffe2, 0xfffff2,
     47                 0x1fffe4, 0x1fffe5, 0x3ffffe8, 0x3ffffe9, 0xffffffd, 0x7ffffe3, 0x7ffffe4, 0x7ffffe5,
     48                 0xfffec, 0xfffff3, 0xfffed, 0x1fffe6, 0x3fffe9, 0x1fffe7, 0x1fffe8, 0x7ffff3,
     49                 0x3fffea, 0x3fffeb, 0x1ffffee, 0x1ffffef, 0xfffff4, 0xfffff5, 0x3ffffea, 0x7ffff4,
     50                 0x3ffffeb, 0x7ffffe6, 0x3ffffec, 0x3ffffed, 0x7ffffe7, 0x7ffffe8, 0x7ffffe9, 0x7ffffea,
     51                 0x7ffffeb, 0xffffffe, 0x7ffffec, 0x7ffffed, 0x7ffffee, 0x7ffffef, 0x7fffff0, 0x3ffffee,
     52             ];
     53
     54             private const array LENGTHS = [
     55                 13, 23, 28, 28, 28, 28, 28, 28, 28, 24, 30, 28, 28, 30, 28, 28,
     56                 28, 28, 28, 28, 28, 28, 30, 28, 28, 28, 28, 28, 28, 28, 28, 28,
     57                 6, 10, 10, 12, 13, 6, 8, 11, 10, 10, 8, 11, 8, 6, 6, 6,
     58                 5, 5, 5, 6, 6, 6, 6, 6, 6, 6, 7, 8, 15, 6, 12, 10,
     59                 13, 6, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7,
     60                 7, 7, 7, 7, 7, 7, 7, 7, 8, 7, 8, 13, 19, 13, 14, 6,
     61                 15, 5, 6, 5, 6, 5, 6, 6, 6, 5, 7, 7, 6, 6, 6, 5,
     62                 6, 7, 6, 5, 5, 6, 7, 7, 7, 7, 7, 15, 11, 14, 13, 28,
     63                 20, 22, 20, 20, 22, 22, 22, 23, 22, 23, 23, 23, 23, 23, 24, 23,
     64                 24, 24, 22, 23, 24, 23, 23, 23, 23, 21, 22, 23, 22, 23, 23, 24,
     65                 22, 21, 20, 22, 22, 23, 23, 21, 23, 22, 22, 24, 21, 22, 23, 23,
     66                 21, 21, 22, 21, 23, 22, 23, 23, 20, 22, 22, 22, 23, 22, 22, 23,
     67                 26, 26, 20, 19, 22, 23, 22, 25, 26, 26, 26, 27, 27, 26, 24, 25,
     68                 19, 21, 26, 27, 27, 26, 27, 24, 21, 21, 26, 26, 28, 27, 27, 27,
     69                 20, 24, 20, 21, 22, 21, 21, 23, 22, 22, 25, 25, 24, 24, 26, 23,
     70                 26, 27, 26, 26, 27, 27, 27, 27, 27, 28, 27, 27, 27, 27, 27, 26,
     71             ];
     72
     73             /** @var list<list<int>>|null */
     74             private static ?array $steps = null;
     75
     76             /** @var array<int, true>|null */
     77             private static ?array $accepting = null;
     78
+    79   231x      public static function encode(string $bytes): string
     80             {
+    81   231x          $out = '';
+    82   231x          $bits = 0;
+    83   231x          $count = 0;
+    84   231x          $length = strlen($bytes);
     85
+    86   231x          for ($i = 0; $i < $length; ++$i) {
+    87   231x              $byte = ord($bytes[$i]);
+    88   231x              $bits = ($bits << self::LENGTHS[$byte]) | self::CODES[$byte];
+    89   231x              $count += self::LENGTHS[$byte];
     90
+    91   231x              while ($count >= 8) {
+    92   231x                  $count -= 8;
+    93   231x                  $out .= chr(($bits >> $count) & 0xff);
     94                     }
     95
+    96   231x              $bits &= (1 << $count) - 1;
     97                 }
     98
+    99   231x          if ($count > 0) {
+   100   230x              $out .= chr((($bits << (8 - $count)) | ((1 << (8 - $count)) - 1)) & 0xff);
    101                 }
    102
+   103   231x          return $out;
    104             }
    105
+   106   230x      public static function length(string $bytes): int
    107             {
+   108   230x          $bits = 0;
+   109   230x          $length = strlen($bytes);
    110
+   111   230x          for ($i = 0; $i < $length; ++$i) {
+   112   230x              $bits += self::LENGTHS[ord($bytes[$i])];
    113                 }
    114
+   115   230x          return intdiv($bits + 7, 8);
    116             }
    117
+   118   120x      public static function decode(string $bytes, int $maxLength): string
    119             {
+   120   120x          $steps = self::steps();
+   121   120x          $out = '';
+   122   120x          $produced = 0;
+   123   120x          $state = 0;
+   124   120x          $length = strlen($bytes);
    125
+   126   120x          for ($i = 0; $i < $length; ++$i) {
+   127   120x              $byte = ord($bytes[$i]);
    128
+   129   120x              foreach ([$byte >> 4, $byte & 0x0f] as $nibble) {
+   130   120x                  $step = $steps[$state][$nibble];
    131
+   132   120x                  if ($step < 0) {
+   133     1x                      throw new ProtocolError(ErrorCode::CompressionError, 'the HPACK block holds a Huffman string with the end-of-string symbol in it');
    134                         }
    135
+   136   120x                  $state = $step & 0xffff;
+   137   120x                  $symbol = $step >> 16;
    138
+   139   120x                  if ($symbol > 0) {
+   140   119x                      if (++$produced > $maxLength) {
+   141     1x                          throw new ProtocolError(ErrorCode::CompressionError, sprintf('the HPACK block holds a Huffman string longer than %d bytes', $maxLength));
    142                             }
    143
+   144   119x                      $out .= chr(($symbol - 1) & 0xff);
    145                         }
    146                     }
    147                 }
    148
+   149   118x          if (!isset(self::$accepting[$state])) {
+   150     2x              throw new ProtocolError(ErrorCode::CompressionError, 'the HPACK block holds a Huffman string with invalid padding');
    151                 }
    152
+   153   116x          return $out;
    154             }
    155
    156             /** @return list<list<int>> */
+   157   120x      private static function steps(): array
    158             {
+   159   120x          if (self::$steps !== null) {
+   160   120x              return self::$steps;
    161                 }
    162
+   163     1x          $child = [];
+   164     1x          $leaf = [-1];
    165
+   166     1x          foreach ([...self::CODES, self::EOS_CODE] as $symbol => $code) {
+   167     1x              $length = $symbol === 256 ? self::EOS_LENGTH : self::LENGTHS[$symbol];
+   168     1x              $node = 0;
    169
+   170     1x              for ($bit = $length - 1; $bit >= 0; --$bit) {
+   171     1x                  $edge = $node * 2 + (($code >> $bit) & 1);
    172
+   173     1x                  if (!isset($child[$edge])) {
+   174     1x                      $child[$edge] = count($leaf);
+   175     1x                      $leaf[] = -1;
    176                         }
    177
+   178     1x                  $node = $child[$edge];
    179                     }
    180
+   181     1x              $leaf[$node] = $symbol;
    182                 }
    183
+   184     1x          $accepting = [0 => true];
+   185     1x          $node = 0;
    186
+   187     1x          for ($depth = 1; $depth <= 7; ++$depth) {
+   188     1x              $node = $child[$node * 2 + 1] ?? 0;
+   189     1x              $accepting[$node] = true;
    190                 }
    191
+   192     1x          $steps = [];
    193
+   194     1x          foreach ($leaf as $index => $symbolAt) {
+   195     1x              if ($symbolAt !== -1) {
+   196     1x                  $steps[] = [];
    197
+   198     1x                  continue;
    199                     }
    200
+   201     1x              $row = [];
    202
+   203     1x              for ($nibble = 0; $nibble < 16; ++$nibble) {
+   204     1x                  $node = $index;
+   205     1x                  $emitted = 0;
    206
+   207     1x                  for ($bit = 3; $bit >= 0; --$bit) {
+   208     1x                      $node = $child[$node * 2 + (($nibble >> $bit) & 1)] ?? 0;
+   209     1x                      $symbol = $leaf[$node] ?? -1;
    210
+   211     1x                      if ($symbol === 256) {
+   212     1x                          $emitted = -1;
    213
+   214     1x                          break;
    215                             }
    216
+   217     1x                      if ($symbol !== -1) {
+   218     1x                          $emitted = $symbol + 1;
+   219     1x                          $node = 0;
    220                             }
    221                         }
    222
+   223     1x                  $row[] = $emitted < 0 ? -1 : ($emitted << 16) | $node;
    224                     }
    225
+   226     1x              $steps[] = $row;
    227                 }
    228
+   229     1x          self::$accepting = $accepting;
    230
+   231     1x          return self::$steps = $steps;
    232             }
    233         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
