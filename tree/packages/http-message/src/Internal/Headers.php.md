[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-message](../../README.md) / [src](../README.md) / [Internal](README.md) / `Headers.php`

# `packages/http-message/src/Internal/Headers.php`

**100.0%** of lines covered: 49 of 49.

[View on GitHub](https://github.com/psr-components/psr-components/blob/498f2cc857d4006fc2d07214ac7395068980c879/packages/http-message/src/Internal/Headers.php) at `498f2cc`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Message\Internal;
      6
      7         use PsrComponents\Http\Message\Exceptions\InvalidHeader;
      8
      9         /**
     10          * @internal
     11          */
     12         final class Headers
     13         {
     14             private const string TOKEN = "/^[!#$%&'*+\-.^_`|~0-9A-Za-z]+$/D";
     15
     16             private const string VALUE = '/^[\x09\x20-\x7E\x80-\xFF]*$/D';
     17
     18             /**
     19              * @param array<array-key, mixed> $headers
     20              * @return array{array<string, list<string>>, array<string, string>}
     21              */
+    22   410x      public static function parse(array $headers, string $host = ''): array
     23             {
+    24   410x          $values = [];
+    25   410x          $names = [];
+    26   410x          $seeded = $host !== '';
     27
+    28   410x          if ($seeded) {
+    29   334x              $values['Host'] = [self::value('Host', $host)];
+    30   332x              $names['host'] = 'Host';
     31                 }
     32
+    33   408x          foreach ($headers as $key => $value) {
+    34   408x              $name = (string) $key;
     35
+    36   408x              if (is_string($value) && preg_match(self::TOKEN, $name) === 1) {
+    37   401x                  $value = trim($value, " \t");
     38
+    39   401x                  if (preg_match(self::VALUE, $value) !== 1) {
+    40     4x                      throw new InvalidHeader($name, $value);
     41                         }
     42
+    43   397x                  $list = [$value];
     44                     } else {
+    45    12x                  $list = self::values($name, $value);
     46                     }
     47
+    48   400x              $lower = strtolower($name);
     49
+    50   400x              if ($seeded && $lower === 'host') {
+    51    11x                  $seeded = false;
+    52    11x                  unset($values['Host'], $names['host']);
     53                     }
     54
+    55   400x              if (isset($names[$lower])) {
+    56     1x                  $original = $names[$lower];
+    57     1x                  $values[$original] = [...$values[$original], ...$list];
     58
+    59     1x                  continue;
     60                     }
     61
+    62   400x              $names[$lower] = $name;
+    63   400x              $values[$name] = $list;
     64                 }
     65
+    66   400x          return [$values, $names];
     67             }
     68
     69             /**
     70              * @param array<string, list<string>> $values
     71              * @param array<string, string> $names
     72              * @return array{array<string, list<string>>, array<string, string>}
     73              */
+    74    36x      public static function withHost(array $values, array $names, string $host): array
     75             {
+    76    36x          unset($values[$names['host'] ?? '']);
     77
+    78    36x          return [['Host' => [self::value('Host', $host)]] + $values, ['host' => 'Host'] + $names];
     79             }
     80
+    81     2x      public static function host(string $host): string
     82             {
+    83     2x          return self::value('Host', $host);
     84             }
     85
+    86    27x      public static function isToken(string $value): bool
     87             {
+    88    27x          return preg_match(self::TOKEN, $value) === 1;
     89             }
     90
     91             /** @return non-empty-list<string> */
+    92   528x      public static function values(string $name, mixed $value): array
     93             {
+    94   528x          if (preg_match(self::TOKEN, $name) !== 1) {
+    95    23x              throw new InvalidHeader($name);
     96                 }
     97
+    98   506x          if (is_string($value)) {
+    99   471x              $value = trim($value, " \t");
    100
+   101   471x              if (preg_match(self::VALUE, $value) !== 1) {
+   102    11x                  throw new InvalidHeader($name, $value);
    103                     }
    104
+   105   461x              return [$value];
    106                 }
    107
+   108    41x          if (!is_array($value)) {
+   109    14x              return [self::value($name, $value)];
    110                 }
    111
+   112    27x          if ($value === []) {
+   113     7x              throw new InvalidHeader($name, type: 'an empty array');
    114                 }
    115
+   116    20x          return array_map(static fn(mixed $item): string => self::value($name, $item), array_values($value));
    117             }
    118
+   119   389x      private static function value(string $name, mixed $value): string
    120             {
+   121   389x          if (!is_string($value)) {
+   122    14x              if (!is_int($value) && !is_float($value)) {
+   123    13x                  throw new InvalidHeader($name, type: get_debug_type($value));
    124                     }
    125
+   126     1x              $value = (string) $value;
    127                 }
    128
+   129   376x          $value = trim($value, " \t");
    130
+   131   376x          if (preg_match(self::VALUE, $value) !== 1) {
+   132     8x              throw new InvalidHeader($name, $value);
    133                 }
    134
+   135   376x          return $value;
    136             }
    137         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
