[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Names.php`

# `packages/dns/src/Internal/Names.php`

**100.0%** of lines covered: 107 of 107.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/dns/src/Internal/Names.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-30 | added | 100.0% | [#107 feat\(dns\): add a non-blocking resolver package](https://github.com/psr-components/psr-components/pull/107) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Dns\Internal;
      6
      7         use PsrComponents\Dns\Exceptions\InvalidName;
      8
      9         /** @internal */
     10         final class Names
     11         {
     12             private const string UNPRINTED = '/[^\x21-\x2d\x2f-\x5b\x5d-\x7e]/';
     13
     14             /** @psalm-taint-escape unserialize */
+    15  1037x      public static function ascii(string $name): string
     16             {
+    17  1037x          if (preg_match('/\A(?:[A-Za-z0-9_-]{1,63}\.)*[A-Za-z0-9_-]{1,63}\.?\z/', $name) === 1 && \strlen(rtrim($name, '.')) <= 253) {
+    18   748x              return str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
     19                 }
     20
+    21   308x          if ($name === '') {
+    22     9x              throw new InvalidName($name, 'is empty');
     23                 }
     24
+    25   299x          if ($name === '.') {
+    26    46x              return '.';
     27                 }
     28
+    29   253x          $checked = preg_match('/[^\x00-\x7f]/', $name) === 1 ? Idn::ascii($name) : $name;
     30
+    31   246x          if (str_ends_with($checked, '.')) {
+    32     6x              $checked = substr($checked, 0, -1);
     33                 }
     34
+    35   246x          $fault = self::fault($checked);
     36
+    37   246x          if ($fault !== null) {
+    38   239x              throw new InvalidName($name, $fault);
     39                 }
     40
+    41     7x          return $checked;
     42             }
     43
+    44    29x      public static function valid(string $name): bool
     45             {
+    46    29x          return $name === '.' || self::fault($name) === null;
     47             }
     48
+    49   187x      public static function canonical(string $text): ?string
     50             {
+    51   187x          $escapes = strspn(strrev(substr($text, 0, -1)), '\\');
+    52   187x          $bare = $text !== '.' && str_ends_with($text, '.') && $escapes % 2 === 0 ? substr($text, 0, -1) : $text;
     53
     54                 try {
+    55   187x              return self::read(self::wire($bare), 0)[0];
+    56     9x          } catch (InvalidName) {
+    57     9x              return null;
     58                 }
     59             }
     60
+    61   720x      public static function wire(string $name): string
     62             {
+    63   720x          if ($name === '.') {
+    64    61x              return "\x00";
     65                 }
     66
+    67   665x          $labels = str_contains($name, '\\') ? self::unescape($name) : explode('.', $name);
+    68   663x          $wire = '';
     69
+    70   663x          foreach ($labels as $label) {
+    71   663x              $length = \strlen($label);
     72
+    73   663x              if ($length === 0) {
+    74    13x                  throw new InvalidName($name, 'has an empty label');
     75                     }
     76
+    77   663x              if ($length > 63) {
+    78     4x                  throw new InvalidName($name, 'has a label longer than 63 bytes');
     79                     }
     80
+    81   661x              $wire .= \chr($length) . $label;
     82                 }
     83
+    84   654x          if (\strlen($wire) > 254) {
+    85     1x              throw new InvalidName($name, 'is longer than 255 bytes on the wire');
     86                 }
     87
+    88   653x          return $wire . "\x00";
     89             }
     90
     91             /** @return array{string, int} */
+    92   781x      public static function read(string $message, int $offset): array
     93             {
+    94   781x          $end = \strlen($message);
+    95   781x          $floor = $offset;
+    96   781x          $at = $offset;
+    97   781x          $after = null;
+    98   781x          $pointers = 0;
+    99   781x          $wire = 1;
+   100   781x          $labels = [];
    101
+   102   781x          while (true) {
+   103   781x              if ($at >= $end) {
+   104    35x                  throw new Malformed('a name runs past the end of the message');
    105                     }
    106
+   107   769x              $length = \ord($message[$at]);
    108
+   109   769x              if ($length === 0) {
+   110   740x                  return [$labels === [] ? '.' : implode('.', $labels), $after ?? $at + 1];
    111                     }
    112
+   113   726x              if ($length >= 0xc0) {
+   114    39x                  if ($at + 1 >= $end) {
+   115     4x                      throw new Malformed('a compression pointer is cut off at the end of the message');
    116                         }
    117
+   118    36x                  $target = (($length & 0x3f) << 8) | \ord($message[$at + 1]);
    119
+   120    36x                  if ($target >= $floor) {
+   121    12x                      throw new Malformed('a compression pointer does not point back to an earlier name');
    122                         }
    123
+   124    26x                  if (++$pointers > 127) {
+   125     2x                      throw new Malformed('a name follows too many compression pointers');
    126                         }
    127
+   128    26x                  $after ??= $at + 2;
+   129    26x                  $floor = $target;
+   130    26x                  $at = $target;
    131
+   132    26x                  continue;
    133                     }
    134
+   135   713x              if ($length > 63) {
+   136     3x                  throw new Malformed('a label has a reserved type');
    137                     }
    138
+   139   711x              if ($at + 1 + $length > $end) {
+   140     3x                  throw new Malformed('a label runs past the end of the message');
    141                     }
    142
+   143   710x              $wire += 1 + $length;
    144
+   145   710x              if ($wire > 255) {
+   146     3x                  throw new Malformed('a name is longer than 255 bytes');
    147                     }
    148
+   149   710x              $labels[] = self::escape(substr($message, $at + 1, $length));
+   150   710x              $at += 1 + $length;
    151                 }
    152             }
    153
+   154   286x      public static function same(string $one, string $other): bool
    155             {
+   156   286x          return strcasecmp($one, $other) === 0;
    157             }
    158
+   159   465x      private static function fault(string $name): ?string
    160             {
+   161   465x          if (preg_match('/[^A-Za-z0-9_.-]/', $name) === 1) {
+   162   214x              return 'has characters other than letters, digits, hyphens and underscores';
    163                 }
    164
+   165   253x          if (\strlen($name) > 253) {
+   166     5x              return 'is longer than 253 characters';
    167                 }
    168
+   169   248x          foreach (explode('.', $name) as $label) {
+   170   248x              if ($label === '') {
+   171    15x                  return 'has an empty label';
    172                     }
    173
+   174   245x              if (\strlen($label) > 63) {
+   175     7x                  return 'has a label longer than 63 characters';
    176                     }
    177                 }
    178
+   179   226x          return null;
    180             }
    181
+   182   710x      private static function escape(string $label): string
    183             {
+   184   710x          if (preg_match(self::UNPRINTED, $label) !== 1) {
+   185   708x              return $label;
    186                 }
    187
+   188    14x          return (string) preg_replace_callback(
+   189    14x              self::UNPRINTED,
+   190    14x              static fn(array $byte): string => match ($byte[0]) {
+   191     7x                  '.', '\\' => '\\' . $byte[0],
+   192    14x                  default => \sprintf('\\%03d', \ord($byte[0])),
    193                     },
+   194    14x              $label,
+   195    14x          );
    196             }
    197
    198             /** @return list<string> */
+   199    21x      private static function unescape(string $name): array
    200             {
+   201    21x          $labels = [];
+   202    21x          $label = '';
+   203    21x          $length = \strlen($name);
    204
+   205    21x          for ($at = 0; $at < $length; ++$at) {
+   206    21x              $char = $name[$at];
    207
+   208    21x              if ($char === '.') {
+   209    14x                  $labels[] = $label;
+   210    14x                  $label = '';
+   211    21x              } elseif ($char !== '\\') {
+   212    18x                  $label .= $char;
+   213    21x              } elseif (preg_match('/\G\d{3}/', $name, $digits, 0, $at + 1) === 1) {
+   214    12x                  if ((int) $digits[0] > 255) {
+   215     1x                      throw new InvalidName($name, 'has an escape above \255');
    216                         }
    217
+   218    11x                  $label .= \sprintf('%c', $digits[0]);
+   219    11x                  $at += 3;
+   220    11x              } elseif ($at + 1 < $length) {
+   221    10x                  $label .= $name[++$at];
    222                     } else {
+   223     1x                  throw new InvalidName($name, 'ends in a backslash that escapes nothing');
    224                     }
    225                 }
    226
+   227    19x          $labels[] = $label;
    228
+   229    19x          return $labels;
    230             }
    231         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
