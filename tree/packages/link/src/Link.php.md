[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [link](../README.md) / [src](README.md) / `Link.php`

# `packages/link/src/Link.php`

**100.0%** of lines covered: 72 of 72.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/link/src/Link.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Link;
      6
      7         use Error;
      8         use NoDiscard;
      9         use Override;
     10         use Psr\Link\EvolvableLinkInterface;
     11         use PsrComponents\Link\Internal\Rules;
     12         use Stringable;
     13
     14         final class Link implements EvolvableLinkInterface
     15         {
     16             private string $href;
     17
     18             /** @var list<string> */
     19             private array $rels;
     20
     21             /** @var array<array-key, string|int|float|bool|list<string|int|float|bool>> */
     22             private array $attributes;
     23
     24             /**
     25              * @param string|list<string> $rel
     26              * @param array<array-key, string|Stringable|int|float|bool|list<string|Stringable|int|float|bool>> $attributes
     27              */
+    28   154x      public function __construct(string|Stringable $href = '', string|array $rel = [], array $attributes = [])
     29             {
+    30   154x          if (isset($this->href)) {
+    31     1x              throw new Error(\sprintf('Cannot modify readonly property %s::$href', self::class));
     32                 }
     33
+    34   154x          $href = (string) $href;
+    35   154x          $checked = $href;
+    36   154x          $known = [];
     37
+    38   154x          foreach ($attributes as $name => $value) {
+    39    69x              if (!\is_string($value) || !isset(Rules::$names[$name])) {
+    40    41x                  $known = null;
     41
+    42    41x                  break;
     43                     }
     44
+    45    49x              $checked .= $value;
+    46    49x              $known[$name] = $value;
     47                 }
     48
+    49   154x          $plain = preg_match('/[\x00\r\n\x80-\xff]/', $checked) === 0;
+    50   154x          $this->href = $plain || preg_match('/[\x00\r\n\x80-\xff]/', $href) === 0 ? $href : Rules::href($href);
     51
+    52   151x          if (\is_string($rel)) {
+    53    62x              $this->rels = [Rules::$rels[$rel] ?? Rules::rel($rel)];
     54                 } else {
+    55   104x              $rels = [];
     56
+    57   104x              foreach ($rel as $one) {
+    58    92x                  $one = Rules::$rels[$one] ?? Rules::rel($one);
     59
+    60    88x                  if (!\in_array($one, $rels, true)) {
+    61    88x                      $rels[] = $one;
     62                         }
     63                     }
     64
+    65    98x              $this->rels = $rels;
     66                 }
     67
+    68   144x          if ($known !== null) {
+    69   123x              if (!$plain) {
+    70    15x                  foreach ($known as $name => $value) {
+    71    14x                      Rules::attribute((string) $name, $value);
     72                         }
     73                     }
     74
+    75   123x              $this->attributes = $known;
     76
+    77   123x              return;
     78                 }
     79
+    80    41x          $normalised = [];
     81
+    82    41x          foreach ($attributes as $name => $value) {
+    83    41x              $normalised[$name] = \is_string($value) && isset(Rules::$names[$name]) && preg_match('/[\x00\r\n\x80-\xff]/', $value) === 0 ? $value : Rules::attribute((string) $name, $value);
     84                 }
     85
+    86    26x          $this->attributes = $normalised;
     87             }
     88
     89             /**
     90              * @return array{href: string, rels: list<string>, attributes: array<array-key, string|int|float|bool|list<string|int|float|bool>>}
     91              */
+    92     2x      public function __serialize(): array
     93             {
+    94     2x          return ['href' => $this->href, 'rels' => $this->rels, 'attributes' => $this->attributes];
     95             }
     96
     97             /**
     98              * @param array<array-key, mixed> $data
     99              */
+   100     2x      public function __unserialize(array $data): void
    101             {
+   102     2x          $href = $data['href'] ?? null;
+   103     2x          $rels = $data['rels'] ?? null;
+   104     2x          $attributes = $data['attributes'] ?? null;
    105
+   106     2x          if (!\is_string($href) || !\is_array($rels) || !\is_array($attributes)) {
+   107     1x              throw new Error(\sprintf('Invalid serialization data for %s object', self::class));
    108                 }
    109
+   110     2x          $this->href = Rules::href($href);
+   111     2x          $this->rels = [];
+   112     2x          $this->attributes = [];
    113
+   114     2x          foreach ($rels as $rel) {
+   115     2x              if (!\is_string($rel)) {
+   116     1x                  throw new Error(\sprintf('Invalid serialization data for %s object', self::class));
    117                     }
    118
+   119     2x              $rel = Rules::rel($rel);
    120
+   121     2x              if (!\in_array($rel, $this->rels, true)) {
+   122     2x                  $this->rels[] = $rel;
    123                     }
    124                 }
    125
+   126     2x          foreach ($attributes as $name => $value) {
+   127     2x              $this->attributes[$name] = Rules::attribute((string) $name, $value);
    128                 }
    129             }
    130
    131             #[Override]
+   132    80x      public function getHref(): string
    133             {
+   134    80x          return $this->href;
    135             }
    136
    137             #[Override]
+   138    34x      public function isTemplated(): bool
    139             {
+   140    34x          return str_contains($this->href, '{') && preg_match('/\{[^{}]*\}/', $this->href) === 1;
    141             }
    142
    143             /** @return list<string> */
    144             #[Override]
+   145    70x      public function getRels(): array
    146             {
+   147    70x          return $this->rels;
    148             }
    149
    150             /** @return array<array-key, string|int|float|bool|list<string|int|float|bool>> */
    151             #[Override]
+   152    63x      public function getAttributes(): array
    153             {
+   154    63x          return $this->attributes;
    155             }
    156
    157             #[Override]
    158             #[NoDiscard]
+   159     4x      public function withHref(string|Stringable $href): static
    160             {
+   161     4x          $href = (string) $href;
+   162     4x          $new = clone $this;
+   163     4x          $new->href = preg_match('/[\x00\r\n\x80-\xff]/', $href) === 0 ? $href : Rules::href($href);
    164
+   165     4x          return $new;
    166             }
    167
    168             #[Override]
    169             #[NoDiscard]
+   170     7x      public function withRel(string $rel): static
    171             {
+   172     7x          $rel = Rules::rel($rel);
    173
+   174     6x          if (\in_array($rel, $this->rels, true)) {
+   175     2x              return $this;
    176                 }
    177
+   178     5x          $new = clone $this;
+   179     5x          $new->rels[] = $rel;
    180
+   181     5x          return $new;
    182             }
    183
    184             #[Override]
    185             #[NoDiscard]
+   186     4x      public function withoutRel(string $rel): static
    187             {
+   188     4x          $canonical = Rules::canonical($rel);
    189
+   190     4x          $new = clone $this;
+   191     4x          $new->rels = array_values(array_filter($this->rels, static fn(string $one): bool => $one !== $canonical));
    192
+   193     4x          return $new;
    194             }
    195
    196             /**
    197              * @param string|Stringable|int|float|bool|array<mixed> $value
    198              */
    199             #[Override]
    200             #[NoDiscard]
+   201    15x      public function withAttribute(string $attribute, string|Stringable|int|float|bool|array $value): static
    202             {
+   203    15x          $new = clone $this;
+   204    15x          $new->attributes[$attribute] = \is_string($value) && isset(Rules::$names[$attribute]) && preg_match('/[\x00\r\n\x80-\xff]/', $value) === 0 ? $value : Rules::attribute($attribute, $value);
    205
+   206     5x          return $new;
    207             }
    208
    209             #[Override]
    210             #[NoDiscard]
+   211     3x      public function withoutAttribute(string $attribute): static
    212             {
+   213     3x          $new = clone $this;
+   214     3x          unset($new->attributes[$attribute]);
    215
+   216     3x          return $new;
    217             }
    218         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
