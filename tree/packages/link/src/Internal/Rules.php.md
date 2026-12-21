[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [link](../../README.md) / [src](../README.md) / [Internal](README.md) / `Rules.php`

# `packages/link/src/Internal/Rules.php`

**100.0%** of lines covered: 52 of 52.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/link/src/Internal/Rules.php) at `dafbbc2`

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
      7         use PsrComponents\Link\Exceptions\InvalidLink;
      8         use Stringable;
      9
     10         /**
     11          * @internal
     12          */
     13         final class Rules
     14         {
     15             public const string TOKEN = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";
     16
     17             private const int REMEMBERED = 256;
     18
     19             /** @var array<array-key, string> */
     20             public static array $rels = [];
     21
     22             /** @var array<array-key, true> */
     23             public static array $names = [];
     24
+    25    42x      public static function isRel(string $rel): bool
     26             {
+    27    42x          return isset(self::$rels[$rel]) || ($rel !== '' && preg_match('/[\x00-\x20\x7f",;]/u', $rel) === 0);
     28             }
     29
+    30    21x      public static function isName(string $name): bool
     31             {
+    32    21x          return isset(self::$names[$name]) || ($name !== '' && strspn($name, self::TOKEN) === \strlen($name) && strcasecmp($name, 'rel') !== 0 && !str_ends_with($name, '*'));
     33             }
     34
+    35    22x      public static function isText(string $text): bool
     36             {
+    37    22x          return preg_match('/[\r\n\0]/u', $text) === 0;
     38             }
     39
+    40    36x      public static function rel(string $rel): string
     41             {
+    42    36x          if (isset(self::$rels[$rel])) {
+    43     5x              return self::$rels[$rel];
     44                 }
     45
+    46    33x          if (!self::isRel($rel)) {
+    47    11x              throw new InvalidLink(null, \sprintf('The relation "%s" can\'t be written in a Link header: a relation must be non-empty and hold no spaces, control characters, quotes, commas or semicolons, in valid UTF-8. Pass each relation separately.', self::shown($rel)));
     48                 }
     49
+    50    23x          $canonical = self::canonical($rel);
     51
+    52    23x          if ((string) (int) $rel === $rel) {
+    53     4x              return $canonical;
     54                 }
     55
+    56    19x          if (\count(self::$rels) >= self::REMEMBERED) {
+    57     1x              self::$rels = [];
     58                 }
     59
+    60    19x          return self::$rels[$rel] = $canonical;
     61             }
     62
+    63    46x      public static function canonical(string $rel): string
     64             {
+    65    46x          return str_contains($rel, ':') ? $rel : strtolower($rel);
     66             }
     67
+    68    13x      public static function href(string $href): string
     69             {
+    70    13x          self::text($href, null);
     71
+    72     5x          return $href;
     73             }
     74
     75             /**
     76              * @return string|int|float|bool|list<string|int|float|bool>
     77              */
+    78    60x      public static function attribute(string $name, mixed $value): string|int|float|bool|array
     79             {
+    80    60x          if (!isset(self::$names[$name])) {
+    81    27x              self::name($name);
     82                 }
     83
+    84    54x          if (!\is_array($value)) {
+    85    45x              return self::scalar($name, $value);
     86                 }
     87
+    88    25x          $list = [];
     89
+    90    25x          foreach ($value as $item) {
+    91    24x              $list[] = self::scalar($name, $item);
     92                 }
     93
+    94    18x          return $list;
     95             }
     96
+    97    27x      private static function name(string $name): void
     98             {
+    99    27x          if ($name === '' || strspn($name, self::TOKEN) !== \strlen($name)) {
+   100     4x              throw new InvalidLink($name, \sprintf('The attribute name "%s" isn\'t an HTTP token, so a Link header can\'t carry it. Use letters, digits and !#$%%&\'*+-.^_`|~ only.', self::shown($name)));
    101                 }
    102
+   103    23x          if (strcasecmp($name, 'rel') === 0) {
+   104     2x              throw new InvalidLink($name, "Relations aren't attributes. Use withRel() to add a relation.");
    105                 }
    106
+   107    22x          if (str_ends_with($name, '*')) {
+   108     1x              throw new InvalidLink($name, \sprintf('The attribute name "%s" ends in *, which the Link header reserves for encoded values. Set "%s" instead; non-ASCII values are encoded for you.', $name, substr($name, 0, -1)));
    109                 }
    110
+   111    21x          if (\count(self::$names) >= self::REMEMBERED) {
+   112     1x              self::$names = [];
    113                 }
    114
+   115    21x          self::$names[$name] = true;
    116             }
    117
+   118    54x      private static function scalar(string $name, mixed $value): string|int|float|bool
    119             {
+   120    54x          if (\is_string($value)) {
+   121    44x              self::text($value, $name);
    122
+   123    35x              return $value;
    124                 }
    125
+   126    26x          if ($value instanceof Stringable) {
+   127     2x              $value = (string) $value;
+   128     2x              self::text($value, $name);
    129
+   130     2x              return $value;
    131                 }
    132
+   133    24x          if (\is_float($value) && !is_finite($value)) {
+   134     4x              throw new InvalidLink($name, \sprintf('The value of "%s" is %s, which a Link header can\'t carry. Pass a finite number.', $name, Normal::float($value)));
    135                 }
    136
+   137    23x          if (\is_int($value) || \is_float($value) || \is_bool($value)) {
+   138    20x              return $value;
    139                 }
    140
+   141     3x          throw new InvalidLink($name, \sprintf('The value of "%s" is %s; a link attribute takes a string, Stringable, int, float, bool, or a list of those.', $name, get_debug_type($value)));
    142             }
    143
+   144    53x      private static function text(string $text, ?string $attribute): void
    145             {
+   146    53x          if (preg_match('/[\r\n\0]/u', $text) === 0) {
+   147    37x              return;
    148                 }
    149
+   150    23x          $subject = $attribute === null ? 'The href' : \sprintf('The value of "%s"', $attribute);
    151
+   152    23x          if (strpbrk($text, "\r\n\0") !== false) {
+   153    19x              throw new InvalidLink($attribute, \sprintf('%s holds a line break or NUL byte, which could inject another header. Remove it.', $subject));
    154                 }
    155
+   156     4x          throw new InvalidLink($attribute, \sprintf("%s isn't valid UTF-8. Convert it to UTF-8 first.", $subject));
    157             }
    158
+   159    15x      private static function shown(string $text): string
    160             {
+   161    15x          return addcslashes($text, "\0..\37\177");
    162             }
    163         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
