[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [link](../../README.md) / [src](../README.md) / [Internal](README.md) / `Writer.php`

# `packages/link/src/Internal/Writer.php`

**100.0%** of lines covered: 54 of 54.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/link/src/Internal/Writer.php) at `dafbbc2`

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
      7         use Psr\Link\LinkInterface;
      8         use PsrComponents\Link\Exceptions\InvalidLink;
      9         use PsrComponents\Link\Exceptions\LinkNotWritable;
     10         use PsrComponents\Link\Link;
     11         use Stringable;
     12
     13         /**
     14          * @internal
     15          */
     16         final class Writer
     17         {
     18             /**
     19              * @param list<LinkInterface> $links
     20              */
+    21    32x      public static function write(array $links): string
     22             {
+    23    32x          $values = [];
     24
+    25    32x          foreach ($links as $link) {
+    26    32x              $values[] = self::link($link);
     27                 }
     28
+    29    20x          return implode(', ', $values);
     30             }
     31
+    32    32x      private static function link(LinkInterface $link): string
     33             {
+    34    32x          $checked = $link instanceof Link ? $link : self::checked($link);
     35
+    36    27x          if ($checked->isTemplated() || ($checked !== $link && $link->isTemplated())) {
+    37     2x              throw new LinkNotWritable($link, 'It is a URI template. Expand the template first.');
     38                 }
     39
+    40    26x          $rels = $checked->getRels();
     41
+    42    26x          if ($rels === []) {
+    43     1x              throw new LinkNotWritable($link, 'It has no relation. Add one with withRel().');
     44                 }
     45
+    46    26x          $href = $checked->getHref();
+    47    26x          $value = '<' . (preg_match(Uri::UNSAFE, $href) !== 1 ? $href : Uri::encode($href)) . '>; rel="' . addcslashes(implode(' ', $rels), '\\') . '"';
+    48    26x          $attributes = $checked->getAttributes();
     49
+    50    26x          if ($attributes === []) {
+    51    16x              return $value;
     52                 }
     53
+    54    13x          $strings = '';
     55
+    56    13x          foreach ($attributes as $attribute) {
+    57    13x              if (\is_string($attribute)) {
+    58    13x                  $strings .= $attribute;
+    59     7x              } elseif (\is_array($attribute)) {
+    60     5x                  foreach ($attribute as $item) {
+    61     5x                      if (\is_string($item)) {
+    62     5x                          $strings .= $item;
     63                             }
     64                         }
     65                     }
     66                 }
     67
+    68    13x          $extended = preg_match('/[^\t\x20-\x7e]/', $strings) === 1 ? self::extended($attributes) : [];
     69
+    70    13x          foreach ($attributes as $name => $attribute) {
+    71    13x              $name = (string) $name;
     72
+    73    13x              if ($extended === [] && \is_string($attribute)) {
+    74     8x                  $value .= '; ' . $name . '="' . addcslashes($attribute, '"\\') . '"';
     75
+    76     8x                  continue;
     77                     }
     78
+    79    10x              $encoded = isset($extended[strtolower($name)]);
     80
+    81    10x              if (!\is_array($attribute)) {
+    82    10x                  $value .= self::parameter($name, $attribute, $encoded);
     83
+    84    10x                  continue;
     85                     }
     86
+    87     5x              foreach ($attribute as $item) {
+    88     5x                  $value .= self::parameter($name, $item, $encoded);
     89                     }
     90                 }
     91
+    92    13x          return $value;
     93             }
     94
     95             /**
     96              * @param array<array-key, string|int|float|bool|list<string|int|float|bool>> $attributes
     97              *
     98              * @return array<string, true>
     99              */
+   100     8x      private static function extended(array $attributes): array
    101             {
+   102     8x          $extended = [];
    103
+   104     8x          foreach ($attributes as $name => $attribute) {
+   105     8x              foreach (\is_array($attribute) ? $attribute : [$attribute] as $item) {
+   106     8x                  if (\is_string($item) && preg_match('/[^\t\x20-\x7e]/', $item) === 1) {
+   107     8x                      $extended[strtolower((string) $name)] = true;
    108
+   109     8x                      break;
    110                         }
    111                     }
    112                 }
    113
+   114     8x          return $extended;
    115             }
    116
+   117    10x      private static function parameter(string $name, string|int|float|bool $item, bool $extended): string
    118             {
+   119    10x          if (\is_bool($item)) {
+   120     6x              return $item ? '; ' . $name : '';
    121                 }
    122
+   123     9x          if ($extended) {
+   124     8x              return '; ' . $name . "*=UTF-8''" . rawurlencode((string) $item);
    125                 }
    126
+   127     4x          if (\is_string($item)) {
+   128     4x              return '; ' . $name . '="' . addcslashes($item, '"\\') . '"';
    129                 }
    130
+   131     3x          return \sprintf('; %s=%s', $name, $item);
    132             }
    133
+   134    11x      private static function checked(LinkInterface $link): Link
    135             {
    136                 /** @var array<array-key, string|Stringable|int|float|bool|list<string|Stringable|int|float|bool>> $attributes */
+   137    11x          $attributes = $link->getAttributes();
    138
    139                 try {
+   140    11x              return new Link($link->getHref(), array_values($link->getRels()), $attributes);
+   141     9x          } catch (InvalidLink $invalid) {
+   142     9x              throw new LinkNotWritable($link, $invalid->reason);
    143                 }
    144             }
    145         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
