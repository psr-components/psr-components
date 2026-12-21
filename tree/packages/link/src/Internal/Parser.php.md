[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [link](../../README.md) / [src](../README.md) / [Internal](README.md) / `Parser.php`

# `packages/link/src/Internal/Parser.php`

**100.0%** of lines covered: 145 of 145.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/link/src/Internal/Parser.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Link\Internal;
      6
      7         use PsrComponents\Link\Link;
      8
      9         /**
     10          * @internal
     11          */
     12         final class Parser
     13         {
     14             private const string LINKS = '/(*NO_START_OPT)\\G[ \\t,]*+<((?:[A-Za-z0-9\\-._~:\\/?#\\[\\]@!$&\'()*+,;=]++|%[0-9A-Fa-f]{2})*+)>(?:[ \\t]*+;[ \\t]*+(?i:rel)[ \\t]*+=[ \\t]*+("[^"\\\\]*+"|[^ \\t;,"]++)[ \\t]*+(?:,|$)|((?:[ \\t]*+;[ \\t]*+(?:[!#$%&\'*+\\-.^_`|~0-9A-Za-z]++(?:[ \\t]*+=[ \\t]*+(?:"(?:[^"\\\\]++|\\\\.)*+"|[^ \\t;,"][^ \\t;,]*+)?+)?+)?+)*+)[ \\t]*+(?:,|$))/sD';
     15
     16
     17
     18
     19
     20
     21             /**
     22              * @return list<Link>
     23              */
+    24    69x      public static function parse(string $header, ?string $base, bool $fast = true): array
     25             {
+    26    69x          $links = [];
+    27    69x          $length = \strlen($header);
+    28    69x          $at = 0;
     29
+    30    69x          while ($at < $length) {
+    31    69x              $matches = [];
+    32    69x              $count = $fast ? preg_match_all(self::LINKS, $header, $matches, PREG_SET_ORDER, $at) : 0;
     33
+    34    69x              if ($count === false) {
+    35     1x                  $fast = false;
+    36    69x              } elseif ($count > 0) {
+    37    64x                  foreach ($matches as $match) {
+    38    64x                      $at += \strlen($match[0]);
+    39    64x                      $rel = $match[2] ?? '';
+    40    64x                      $params = [];
     41
+    42    64x                      if ($rel === '') {
+    43    27x                          $rel = null;
+    44    27x                          self::params($match[3] ?? '', $rel, $params);
+    45    50x                      } elseif ($rel[0] === '"') {
+    46    15x                          $rel = substr($rel, 1, -1);
     47                             }
     48
+    49    64x                      $link = self::link($match[1], $rel, $params, $base);
     50
+    51    64x                      if ($link instanceof \PsrComponents\Link\Link) {
+    52    63x                          $links[] = $link;
     53                             }
     54                         }
     55
+    56    64x                  continue;
     57                     }
     58
+    59    48x              if (!self::scan($header, $at, $length, $base, $links)) {
+    60     1x                  break;
     61                     }
     62                 }
     63
+    64    69x          return $links;
     65             }
     66
     67             /**
     68              * @param list<Link> $links
     69              */
+    70    48x      private static function scan(string $header, int &$at, int $length, ?string $base, array &$links): bool
     71             {
+    72    48x          $at += strspn($header, " \t,", $at);
     73
+    74    48x          if ($at >= $length) {
+    75    18x              return true;
     76                 }
     77
+    78    44x          if ($header[$at] !== '<') {
+    79     7x              $at = self::skip($header, $at, $length);
     80
+    81     7x              return true;
     82                 }
     83
+    84    39x          $close = strpos($header, '>', $at + 1);
     85
+    86    39x          if ($close === false) {
+    87     1x              return false;
     88                 }
     89
+    90    38x          $open = (int) strrpos($header, '<', $close - $length);
     91
+    92    38x          if ($open > $at) {
+    93     4x              $at = $open;
     94
+    95     4x              return true;
     96                 }
     97
+    98    36x          $href = substr($header, $at + 1, $close - $at - 1);
+    99    36x          $found = [];
+   100    36x          $at = self::prefix($header, $close + 1, $length, $found);
+   101    36x          $at += strspn($header, " \t", $at);
    102
+   103    36x          if ($at < $length && $header[$at] !== ',') {
+   104    25x              $at = self::skip($header, $at, $length);
    105
+   106    25x              return true;
    107                 }
    108
+   109    14x          $rel = null;
+   110    14x          $params = [];
    111
+   112    14x          foreach ($found as [$name, $value]) {
+   113    14x              self::parameter($name, $value, $rel, $params);
    114                 }
    115
+   116    14x          $link = self::link(Uri::encode($href), $rel, $params, $base);
    117
+   118    14x          if ($link instanceof Link) {
+   119    13x              $links[] = $link;
    120                 }
    121
+   122    14x          return true;
    123             }
    124
    125             /**
    126              * @param list<array{string, string|true}> $found
    127              */
+   128    52x      private static function prefix(string $header, int $at, int $length, array &$found): int
    129             {
+   130    52x          while (true) {
+   131    52x              $next = $at + strspn($header, " \t", $at);
    132
+   133    52x              if ($next >= $length || $header[$next] !== ';') {
+   134    44x                  return $at;
    135                     }
    136
+   137    49x              $next += 1 + strspn($header, " \t", $next + 1);
+   138    49x              $size = strspn($header, Rules::TOKEN, $next);
    139
+   140    49x              if ($size === 0) {
+   141     5x                  $at = $next;
    142
+   143     5x                  continue;
    144                     }
    145
+   146    48x              $name = substr($header, $next, $size);
+   147    48x              $at = $next + $size;
+   148    48x              $next = $at + strspn($header, " \t", $at);
    149
+   150    48x              if ($next >= $length || $header[$next] !== '=') {
+   151     9x                  $found[] = [$name, true];
    152
+   153     9x                  continue;
    154                     }
    155
+   156    48x              $next += 1 + strspn($header, " \t", $next + 1);
    157
+   158    48x              if ($next < $length && $header[$next] === '"') {
+   159    35x                  $end = self::quoted($header, $next, $length);
    160
+   161    35x                  if ($end === null) {
+   162     8x                      return $next;
    163                         }
    164
+   165    31x                  $found[] = [$name, substr($header, $next, $end - $next)];
+   166    31x                  $at = $end;
    167
+   168    31x                  continue;
    169                     }
    170
+   171    41x              $size = strcspn($header, " \t;,", $next);
+   172    41x              $found[] = [$name, substr($header, $next, $size)];
+   173    41x              $at = $next + $size;
    174                 }
    175             }
    176
+   177    41x      private static function quoted(string $header, int $at, int $length): ?int
    178             {
+   179    41x          ++$at;
    180
+   181    41x          while ($at < $length) {
+   182    41x              $at += strcspn($header, '"\\', $at);
    183
+   184    41x              if ($at >= $length) {
+   185    12x                  return null;
    186                     }
    187
+   188    38x              if ($header[$at] === '"') {
+   189    35x                  return $at + 1;
    190                     }
    191
+   192    11x              $at += 2;
    193                 }
    194
+   195     4x          return null;
    196             }
    197
    198             /**
    199              * @param array<array-key, list<string|true|array{string|true}>> $params
    200              */
+   201    27x      private static function params(string $text, string|true|null &$rel, array &$params): void
    202             {
+   203    27x          if (stripos($text, 'rel') === false) {
+   204     3x              return;
    205                 }
    206
+   207    24x          $found = [];
+   208    24x          self::prefix($text, 0, \strlen($text), $found);
    209
+   210    24x          foreach ($found as [$name, $value]) {
+   211    24x              self::parameter($name, $value, $rel, $params);
    212                 }
    213             }
    214
    215             /**
    216              * @param array<array-key, list<string|true|array{string|true}>> $params
    217              */
+   218    30x      private static function parameter(string $name, string|true $value, string|true|null &$rel, array &$params): void
    219             {
+   220    30x          if (\is_string($value) && str_starts_with($value, '"')) {
+   221    19x              $value = substr($value, 1, -1);
    222
+   223    19x              if (str_contains($value, '\\')) {
+   224     5x                  $value = (string) preg_replace('/\\\\(.)/s', '$1', $value);
    225                     }
    226                 }
    227
+   228    30x          $name = strtolower($name);
    229
+   230    30x          if ($name === 'rel') {
+   231    30x              $rel ??= $value;
+   232    22x          } elseif (str_ends_with($name, '*')) {
+   233    10x              $params[substr($name, 0, -1)][] = [$value];
    234                 } else {
+   235    20x              $params[$name][] = $value;
    236                 }
    237             }
    238
    239             /**
    240              * @param array<array-key, list<string|true|array{string|true}>> $params
    241              */
+   242    65x      private static function link(string $href, string|true|null $rel, array $params, ?string $base): ?Link
    243             {
+   244    65x          if (!\is_string($rel)) {
+   245     4x              return null;
    246                 }
    247
+   248    65x          if (isset(Rules::$rels[$rel])) {
+   249    60x              $rels = [Rules::$rels[$rel]];
    250                 } else {
+   251    18x              $rels = [];
    252
+   253    18x              foreach (explode(' ', strtr($rel, "\t\r\n", '   ')) as $one) {
+   254    18x                  if (Rules::isRel($one)) {
+   255    15x                      $rels[] = $one;
    256                         }
    257                     }
    258
+   259    18x              if ($rels === []) {
+   260     3x                  return null;
    261                     }
    262                 }
    263
+   264    64x          $attributes = [];
    265
+   266    64x          foreach ($params as $name => $entries) {
+   267    22x              $name = (string) $name;
+   268    22x              $plain = [];
+   269    22x              $extended = [];
+   270    22x              $decoded = false;
    271
+   272    22x              foreach ($entries as $entry) {
+   273    22x                  if ($entry === true) {
+   274     8x                      $plain[] = true;
+   275     8x                      $extended[] = true;
+   276    22x                  } elseif (\is_string($entry)) {
+   277    19x                      if (Rules::isText($entry)) {
+   278    18x                          $plain[] = $entry;
    279                             }
+   280    10x                  } elseif (\is_string($entry[0]) && ($text = self::decode($entry[0])) !== null) {
+   281     9x                      $extended[] = $text;
+   282     9x                      $decoded = true;
    283                         }
    284                     }
    285
+   286    22x              $kept = $decoded ? $extended : $plain;
    287
+   288    22x              if ($kept !== [] && Rules::isName($name)) {
+   289    21x                  $attributes[$name] = \count($kept) === 1 ? $kept[0] : $kept;
    290                     }
    291                 }
    292
+   293    64x          return new Link($base === null ? $href : Resolver::resolve($href, $base), $rels, $attributes);
    294             }
    295
+   296    10x      private static function decode(string $value): ?string
    297             {
+   298    10x          if (preg_match("/^([^']*)'[^']*'(.*)$/sD", $value, $match) !== 1 || strcasecmp($match[1], 'UTF-8') !== 0) {
+   299     3x              return null;
    300                 }
    301
+   302     9x          $text = rawurldecode($match[2]);
    303
+   304     9x          return Rules::isText($text) ? $text : null;
    305             }
    306
+   307    30x      private static function skip(string $header, int $at, int $length): int
    308             {
+   309    30x          while (true) {
+   310    30x              $at += strcspn($header, ',"', $at);
    311
+   312    30x              if ($at >= $length) {
+   313    21x                  return $length;
    314                     }
    315
+   316    27x              if ($header[$at] === ',') {
+   317    10x                  return $at + 1;
    318                     }
    319
+   320    21x              $at = self::quoted($header, $at, $length) ?? $length;
    321                 }
    322             }
    323         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
