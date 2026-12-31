[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-message](../../README.md) / [src](../README.md) / [Internal](README.md) / `Headers.php`

# `packages/http-message/src/Internal/Headers.php`

**100.0%** of lines covered: 49 of 49.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-message/src/Internal/Headers.php) at `7d2aeea`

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
+    22   424x      public static function parse(array $headers, string $host = ''): array
     23             {
     24                 /** @var array<string, list<string>> $values */
+    25   424x          $values = [];
+    26   424x          $names = [];
+    27   424x          $seeded = $host !== '';
     28
+    29   424x          if ($seeded) {
+    30   348x              $values['Host'] = [self::value('Host', $host)];
+    31   346x              $names['host'] = 'Host';
     32                 }
     33
+    34   422x          foreach ($headers as $key => $value) {
+    35   422x              $name = (string) $key;
     36
+    37   422x              if (is_string($value) && preg_match(self::TOKEN, $name) === 1) {
+    38   415x                  $value = trim($value, " \t");
     39
+    40   415x                  if (preg_match(self::VALUE, $value) !== 1) {
+    41     4x                      throw new InvalidHeader($name, $value);
     42                         }
     43
+    44   411x                  $list = [$value];
     45                     } else {
+    46    12x                  $list = self::values($name, $value);
     47                     }
     48
+    49   414x              $lower = strtolower($name);
     50
+    51   414x              if ($seeded && $lower === 'host') {
+    52    11x                  $seeded = false;
+    53    11x                  unset($values['Host'], $names['host']);
     54                     }
     55
+    56   414x              if (isset($names[$lower])) {
+    57     1x                  $original = $names[$lower];
+    58     1x                  $values[$original] = [...$values[$original], ...$list];
     59
+    60     1x                  continue;
     61                     }
     62
+    63   414x              $names[$lower] = $name;
+    64   414x              $values[$name] = $list;
     65                 }
     66
+    67   414x          return [$values, $names];
     68             }
     69
     70             /**
     71              * @param array<string, list<string>> $values
     72              * @param array<string, string> $names
     73              * @return array{array<string, list<string>>, array<string, string>}
     74              */
+    75    38x      public static function withHost(array $values, array $names, string $host): array
     76             {
+    77    38x          unset($values[$names['host'] ?? '']);
     78
+    79    38x          return [['Host' => [self::value('Host', $host)]] + $values, ['host' => 'Host'] + $names];
     80             }
     81
+    82     2x      public static function host(string $host): string
     83             {
+    84     2x          return self::value('Host', $host);
     85             }
     86
+    87    27x      public static function isToken(string $value): bool
     88             {
+    89    27x          return preg_match(self::TOKEN, $value) === 1;
     90             }
     91
     92             /** @return non-empty-list<string> */
+    93   571x      public static function values(string $name, mixed $value): array
     94             {
+    95   571x          if (preg_match(self::TOKEN, $name) !== 1) {
+    96    23x              throw new InvalidHeader($name);
     97                 }
     98
+    99   549x          if (is_string($value)) {
+   100   514x              $value = trim($value, " \t");
    101
+   102   514x              if (preg_match(self::VALUE, $value) !== 1) {
+   103    11x                  throw new InvalidHeader($name, $value);
    104                     }
    105
+   106   504x              return [$value];
    107                 }
    108
+   109    41x          if (!is_array($value)) {
+   110    14x              return [self::value($name, $value)];
    111                 }
    112
+   113    27x          if ($value === []) {
+   114     7x              throw new InvalidHeader($name, type: 'an empty array');
    115                 }
    116
+   117    20x          return array_map(static fn(mixed $item): string => self::value($name, $item), array_values($value));
    118             }
    119
+   120   405x      private static function value(string $name, mixed $value): string
    121             {
+   122   405x          if (!is_string($value)) {
+   123    14x              if (!is_int($value) && !is_float($value)) {
+   124    13x                  throw new InvalidHeader($name, type: get_debug_type($value));
    125                     }
    126
+   127     1x              $value = (string) $value;
    128                 }
    129
+   130   392x          $value = trim($value, " \t");
    131
+   132   392x          if (preg_match(self::VALUE, $value) !== 1) {
+   133     8x              throw new InvalidHeader($name, $value);
    134                 }
    135
+   136   392x          return $value;
    137             }
    138         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
