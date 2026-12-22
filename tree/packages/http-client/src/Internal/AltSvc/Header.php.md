[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [AltSvc](README.md) / `Header.php`

# `packages/http-client/src/Internal/AltSvc/Header.php`

**100.0%** of lines covered: 108 of 108.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/AltSvc/Header.php) at `9babd60`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | added | 100.0% | [#57 feat\(http-client\): Http3::Negotiate with Alt-Svc](https://github.com/psr-components/psr-components/pull/57) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\AltSvc;
      6
      7         /**
      8          * @internal
      9          */
     10         final readonly class Header
     11         {
     12             public const int MAX_LENGTH = 4096;
     13             public const int MAX_ALTERNATIVES = 16;
     14             public const int DEFAULT_MAX_AGE = 86_400;
     15             public const int MAX_AGE = 2_592_000;
     16
     17             private const string TOKEN = '!#$%&\'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
     18             private const string REG_NAME = '!$&\'()*+,;=%-._~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
     19
+    20   145x      public static function parse(string $value): ?Advertisement
     21             {
+    22   145x          $length = \strlen($value);
     23
+    24   145x          if ($length > self::MAX_LENGTH) {
+    25     1x              return null;
     26                 }
     27
+    28   145x          if (trim($value, " \t") === 'clear') {
+    29    14x              return new Advertisement(true, []);
     30                 }
     31
+    32   141x          $alternatives = [];
+    33   141x          $count = 0;
+    34   141x          $position = 0;
     35
+    36   141x          while (true) {
+    37   141x              self::skipWhitespace($value, $position);
     38
+    39   141x              if ($position >= $length) {
+    40   100x                  break;
     41                     }
     42
+    43   139x              if ($value[$position] === ',') {
+    44    10x                  ++$position;
     45
+    46    10x                  continue;
     47                     }
     48
+    49   138x              $alternative = self::alternative($value, $position);
     50
+    51   138x              if (!$alternative instanceof Alternative) {
+    52    41x                  return null;
     53                     }
     54
+    55   102x              if (++$count <= self::MAX_ALTERNATIVES) {
+    56   102x                  $alternatives[] = $alternative;
     57                     }
     58
+    59   102x              self::skipWhitespace($value, $position);
     60
+    61   102x              if ($position < $length && $value[$position] !== ',') {
+    62     2x                  return null;
     63                     }
     64                 }
     65
+    66   100x          return $count === 0 ? null : new Advertisement(false, $alternatives);
     67             }
     68
+    69   138x      private static function alternative(string $value, int &$position): ?Alternative
     70             {
+    71   138x          $protocol = self::token($value, $position);
     72
+    73   138x          if ($protocol === null || !self::equals($value, $position)) {
+    74     9x              return null;
     75                 }
     76
+    77   131x          $protocol = self::percentDecode($protocol);
+    78   131x          $authority = self::quotedString($value, $position);
     79
+    80   131x          if ($protocol === null || $authority === null) {
+    81    13x              return null;
     82                 }
     83
+    84   122x          $endpoint = self::authority($authority);
     85
+    86   122x          if ($endpoint === null) {
+    87    13x              return null;
     88                 }
     89
+    90   110x          $maxAge = self::DEFAULT_MAX_AGE;
+    91   110x          $length = \strlen($value);
     92
+    93   110x          while (true) {
+    94   110x              self::skipWhitespace($value, $position);
     95
+    96   110x              if ($position >= $length || $value[$position] !== ';') {
+    97   102x                  break;
     98                     }
     99
+   100    34x              ++$position;
+   101    34x              self::skipWhitespace($value, $position);
+   102    34x              $name = self::token($value, $position);
    103
+   104    34x              if ($name === null || !self::equals($value, $position)) {
+   105     3x                  return null;
    106                     }
    107
+   108    31x              $parameter = $position < $length && $value[$position] === '"' ? self::quotedString($value, $position) : self::token($value, $position);
    109
+   110    31x              if ($parameter === null) {
+   111     2x                  return null;
    112                     }
    113
+   114    29x              if (strtolower($name) === 'ma') {
+   115    25x                  if (!self::digits($parameter)) {
+   116     4x                      return null;
    117                         }
    118
+   119    22x                  $maxAge = \strlen(ltrim($parameter, '0')) > 7 ? self::MAX_AGE : min((int) $parameter, self::MAX_AGE);
    120                     }
    121                 }
    122
+   123   102x          return new Alternative($protocol, $endpoint[0], $endpoint[1], $maxAge);
    124             }
    125
+   126   120x      private static function digits(string $value): bool
    127             {
+   128   120x          return $value !== '' && strspn($value, '0123456789') === \strlen($value);
    129             }
    130
+   131   141x      private static function skipWhitespace(string $value, int &$position): void
    132             {
+   133   141x          $position += strspn($value, " \t", $position);
    134             }
    135
+   136   138x      private static function token(string $value, int &$position): ?string
    137             {
+   138   138x          $length = strspn($value, self::TOKEN, $position);
    139
+   140   138x          if ($length === 0) {
+   141     6x              return null;
    142                 }
    143
+   144   137x          $token = substr($value, $position, $length);
+   145   137x          $position += $length;
    146
+   147   137x          return $token;
    148             }
    149
+   150   137x      private static function equals(string $value, int &$position): bool
    151             {
+   152   137x          self::skipWhitespace($value, $position);
    153
+   154   137x          if (($value[$position] ?? '') !== '=') {
+   155     9x              return false;
    156                 }
    157
+   158   131x          ++$position;
+   159   131x          self::skipWhitespace($value, $position);
    160
+   161   131x          return true;
    162             }
    163
+   164   131x      private static function percentDecode(string $token): ?string
    165             {
+   166   131x          $decoded = '';
+   167   131x          $length = \strlen($token);
    168
+   169   131x          for ($index = 0; $index < $length; ++$index) {
+   170   131x              if ($token[$index] !== '%') {
+   171   131x                  $decoded .= $token[$index];
    172
+   173   131x                  continue;
    174                     }
    175
+   176     6x              $hex = substr($token, $index + 1, 2);
    177
+   178     6x              if (\strlen($hex) !== 2 || strspn($hex, '0123456789abcdefABCDEF') !== 2) {
+   179     4x                  return null;
    180                     }
    181
+   182     3x              $decoded .= pack('H2', $hex);
+   183     3x              $index += 2;
    184                 }
    185
+   186   128x          return $decoded;
    187             }
    188
+   189   131x      private static function quotedString(string $value, int &$position): ?string
    190             {
+   191   131x          if (($value[$position] ?? '') !== '"') {
+   192     5x              return null;
    193                 }
    194
+   195   130x          $length = \strlen($value);
+   196   130x          $decoded = '';
    197
+   198   130x          for ($index = $position + 1; $index < $length; ++$index) {
+   199   130x              $character = $value[$index];
    200
+   201   130x              if ($character === '"') {
+   202   125x                  $position = $index + 1;
    203
+   204   125x                  return $decoded;
    205                     }
    206
+   207   129x              if ($character === '\\') {
+   208     5x                  if (++$index >= $length) {
+   209     1x                      return null;
    210                         }
    211
+   212     4x                  $character = $value[$index];
    213                     }
    214
+   215   129x              $code = \ord($character[0]);
    216
+   217   129x              if (($code < 0x20 && $character !== "\t") || $code === 0x7f) {
+   218     3x                  return null;
    219                     }
    220
+   221   129x              $decoded .= $character;
    222                 }
    223
+   224     2x          return null;
    225             }
    226
    227             /** @return array{string, int}|null */
+   228   122x      private static function authority(string $authority): ?array
    229             {
+   230   122x          $colon = strrpos($authority, ':');
    231
+   232   122x          if ($colon === false) {
+   233     2x              return null;
    234                 }
    235
+   236   120x          $digits = substr($authority, $colon + 1);
    237
+   238   120x          if (!self::digits($digits) || \strlen($digits) > 5 || (int) $digits < 1 || (int) $digits > 65_535) {
+   239     6x              return null;
    240                 }
    241
+   242   115x          $host = substr($authority, 0, $colon);
    243
+   244   115x          if ($host !== '' && $host[0] === '[') {
+   245     6x              $address = substr($host, 1, -1);
    246
+   247     6x              return str_ends_with($host, ']') && \strlen((string) inet_pton($address)) === 16 ? [$address, (int) $digits] : null;
    248                 }
    249
+   250   110x          return strspn($host, self::REG_NAME) === \strlen($host) ? [$host, (int) $digits] : null;
    251             }
    252         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
