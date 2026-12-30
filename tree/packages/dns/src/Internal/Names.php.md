[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Names.php`

# `packages/dns/src/Internal/Names.php`

**100.0%** of lines covered: 107 of 107.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/dns/src/Internal/Names.php) at `ffb040d`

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
+    14   929x      public static function ascii(string $name): string
     15             {
+    16   929x          if (preg_match('/\A(?:[A-Za-z0-9_-]{1,63}\.)*[A-Za-z0-9_-]{1,63}\.?\z/', $name) === 1 && \strlen(rtrim($name, '.')) <= 253) {
+    17   640x              return str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
     18                 }
     19
+    20   308x          if ($name === '') {
+    21     9x              throw new InvalidName($name, 'is empty');
     22                 }
     23
+    24   299x          if ($name === '.') {
+    25    46x              return '.';
     26                 }
     27
+    28   253x          $checked = preg_match('/[^\x00-\x7f]/', $name) === 1 ? Idn::ascii($name) : $name;
     29
+    30   246x          if (str_ends_with($checked, '.')) {
+    31     6x              $checked = substr($checked, 0, -1);
     32                 }
     33
+    34   246x          $fault = self::fault($checked);
     35
+    36   246x          if ($fault !== null) {
+    37   239x              throw new InvalidName($name, $fault);
     38                 }
     39
+    40     7x          return $checked;
     41             }
     42
+    43    29x      public static function valid(string $name): bool
     44             {
+    45    29x          return $name === '.' || self::fault($name) === null;
     46             }
     47
+    48   140x      public static function canonical(string $text): ?string
     49             {
+    50   140x          $escapes = strspn(strrev(substr($text, 0, -1)), '\\');
+    51   140x          $bare = $text !== '.' && str_ends_with($text, '.') && $escapes % 2 === 0 ? substr($text, 0, -1) : $text;
     52
     53                 try {
+    54   140x              return self::read(self::wire($bare), 0)[0];
+    55     9x          } catch (InvalidName) {
+    56     9x              return null;
     57                 }
     58             }
     59
+    60   630x      public static function wire(string $name): string
     61             {
+    62   630x          if ($name === '.') {
+    63    61x              return "\x00";
     64                 }
     65
+    66   575x          $labels = str_contains($name, '\\') ? self::unescape($name) : explode('.', $name);
+    67   573x          $wire = '';
     68
+    69   573x          foreach ($labels as $label) {
+    70   573x              $length = \strlen($label);
     71
+    72   573x              if ($length === 0) {
+    73    13x                  throw new InvalidName($name, 'has an empty label');
     74                     }
     75
+    76   573x              if ($length > 63) {
+    77     4x                  throw new InvalidName($name, 'has a label longer than 63 bytes');
     78                     }
     79
+    80   571x              $wire .= \chr($length) . $label;
     81                 }
     82
+    83   564x          if (\strlen($wire) > 254) {
+    84     1x              throw new InvalidName($name, 'is longer than 255 bytes on the wire');
     85                 }
     86
+    87   563x          return $wire . "\x00";
     88             }
     89
     90             /** @return array{string, int} */
+    91   695x      public static function read(string $message, int $offset): array
     92             {
+    93   695x          $end = \strlen($message);
+    94   695x          $floor = $offset;
+    95   695x          $at = $offset;
+    96   695x          $after = null;
+    97   695x          $pointers = 0;
+    98   695x          $wire = 1;
+    99   695x          $labels = [];
    100
+   101   695x          while (true) {
+   102   695x              if ($at >= $end) {
+   103    35x                  throw new Malformed('a name runs past the end of the message');
    104                     }
    105
+   106   683x              $length = \ord($message[$at]);
    107
+   108   683x              if ($length === 0) {
+   109   654x                  return [$labels === [] ? '.' : implode('.', $labels), $after ?? $at + 1];
    110                     }
    111
+   112   640x              if ($length >= 0xc0) {
+   113    39x                  if ($at + 1 >= $end) {
+   114     4x                      throw new Malformed('a compression pointer is cut off at the end of the message');
    115                         }
    116
+   117    36x                  $target = (($length & 0x3f) << 8) | \ord($message[$at + 1]);
    118
+   119    36x                  if ($target >= $floor) {
+   120    12x                      throw new Malformed('a compression pointer does not point back to an earlier name');
    121                         }
    122
+   123    26x                  if (++$pointers > 127) {
+   124     2x                      throw new Malformed('a name follows too many compression pointers');
    125                         }
    126
+   127    26x                  $after ??= $at + 2;
+   128    26x                  $floor = $target;
+   129    26x                  $at = $target;
    130
+   131    26x                  continue;
    132                     }
    133
+   134   627x              if ($length > 63) {
+   135     3x                  throw new Malformed('a label has a reserved type');
    136                     }
    137
+   138   625x              if ($at + 1 + $length > $end) {
+   139     3x                  throw new Malformed('a label runs past the end of the message');
    140                     }
    141
+   142   624x              $wire += 1 + $length;
    143
+   144   624x              if ($wire > 255) {
+   145     3x                  throw new Malformed('a name is longer than 255 bytes');
    146                     }
    147
+   148   624x              $labels[] = self::escape(substr($message, $at + 1, $length));
+   149   624x              $at += 1 + $length;
    150                 }
    151             }
    152
+   153   249x      public static function same(string $one, string $other): bool
    154             {
+   155   249x          return strcasecmp($one, $other) === 0;
    156             }
    157
+   158   465x      private static function fault(string $name): ?string
    159             {
+   160   465x          if (preg_match('/[^A-Za-z0-9_.-]/', $name) === 1) {
+   161   214x              return 'has characters other than letters, digits, hyphens and underscores';
    162                 }
    163
+   164   253x          if (\strlen($name) > 253) {
+   165     5x              return 'is longer than 253 characters';
    166                 }
    167
+   168   248x          foreach (explode('.', $name) as $label) {
+   169   248x              if ($label === '') {
+   170    15x                  return 'has an empty label';
    171                     }
    172
+   173   245x              if (\strlen($label) > 63) {
+   174     7x                  return 'has a label longer than 63 characters';
    175                     }
    176                 }
    177
+   178   226x          return null;
    179             }
    180
+   181   624x      private static function escape(string $label): string
    182             {
+   183   624x          if (preg_match(self::UNPRINTED, $label) !== 1) {
+   184   622x              return $label;
    185                 }
    186
+   187    14x          return (string) preg_replace_callback(
+   188    14x              self::UNPRINTED,
+   189    14x              static fn(array $byte): string => match ($byte[0]) {
+   190     7x                  '.', '\\' => '\\' . $byte[0],
+   191    14x                  default => \sprintf('\\%03d', \ord($byte[0])),
    192                     },
+   193    14x              $label,
+   194    14x          );
    195             }
    196
    197             /** @return list<string> */
+   198    21x      private static function unescape(string $name): array
    199             {
+   200    21x          $labels = [];
+   201    21x          $label = '';
+   202    21x          $length = \strlen($name);
    203
+   204    21x          for ($at = 0; $at < $length; ++$at) {
+   205    21x              $char = $name[$at];
    206
+   207    21x              if ($char === '.') {
+   208    14x                  $labels[] = $label;
+   209    14x                  $label = '';
+   210    21x              } elseif ($char !== '\\') {
+   211    18x                  $label .= $char;
+   212    21x              } elseif (preg_match('/\G\d{3}/', $name, $digits, 0, $at + 1) === 1) {
+   213    12x                  if ((int) $digits[0] > 255) {
+   214     1x                      throw new InvalidName($name, 'has an escape above \255');
    215                         }
    216
+   217    11x                  $label .= \sprintf('%c', $digits[0]);
+   218    11x                  $at += 3;
+   219    11x              } elseif ($at + 1 < $length) {
+   220    10x                  $label .= $name[++$at];
    221                     } else {
+   222     1x                  throw new InvalidName($name, 'ends in a backslash that escapes nothing');
    223                     }
    224                 }
    225
+   226    19x          $labels[] = $label;
    227
+   228    19x          return $labels;
    229             }
    230         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
