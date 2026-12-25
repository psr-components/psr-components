[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [AltSvc](README.md) / `Header.php`

# `packages/http-client/src/Internal/AltSvc/Header.php`

**100.0%** of lines covered: 108 of 108.

[View on GitHub](https://github.com/psr-components/psr-components/blob/18f113a262f346c5826550808bfa2ea3af904fd9/packages/http-client/src/Internal/AltSvc/Header.php) at `18f113a`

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
+    20   146x      public static function parse(string $value): ?Advertisement
     21             {
+    22   146x          $length = \strlen($value);
     23
+    24   146x          if ($length > self::MAX_LENGTH) {
+    25     1x              return null;
     26                 }
     27
+    28   146x          if (trim($value, " \t") === 'clear') {
+    29    14x              return new Advertisement(true, []);
     30                 }
     31
+    32   142x          $alternatives = [];
+    33   142x          $count = 0;
+    34   142x          $position = 0;
     35
+    36   142x          while (true) {
+    37   142x              self::skipWhitespace($value, $position);
     38
+    39   142x              if ($position >= $length) {
+    40   101x                  break;
     41                     }
     42
+    43   140x              if ($value[$position] === ',') {
+    44    10x                  ++$position;
     45
+    46    10x                  continue;
     47                     }
     48
+    49   139x              $alternative = self::alternative($value, $position);
     50
+    51   139x              if (!$alternative instanceof Alternative) {
+    52    41x                  return null;
     53                     }
     54
+    55   103x              if (++$count <= self::MAX_ALTERNATIVES) {
+    56   103x                  $alternatives[] = $alternative;
     57                     }
     58
+    59   103x              self::skipWhitespace($value, $position);
     60
+    61   103x              if ($position < $length && $value[$position] !== ',') {
+    62     2x                  return null;
     63                     }
     64                 }
     65
+    66   101x          return $count === 0 ? null : new Advertisement(false, $alternatives);
     67             }
     68
+    69   139x      private static function alternative(string $value, int &$position): ?Alternative
     70             {
+    71   139x          $protocol = self::token($value, $position);
     72
+    73   139x          if ($protocol === null || !self::equals($value, $position)) {
+    74     9x              return null;
     75                 }
     76
+    77   132x          $protocol = self::percentDecode($protocol);
+    78   132x          $authority = self::quotedString($value, $position);
     79
+    80   132x          if ($protocol === null || $authority === null) {
+    81    13x              return null;
     82                 }
     83
+    84   123x          $endpoint = self::authority($authority);
     85
+    86   123x          if ($endpoint === null) {
+    87    13x              return null;
     88                 }
     89
+    90   111x          $maxAge = self::DEFAULT_MAX_AGE;
+    91   111x          $length = \strlen($value);
     92
+    93   111x          while (true) {
+    94   111x              self::skipWhitespace($value, $position);
     95
+    96   111x              if ($position >= $length || $value[$position] !== ';') {
+    97   103x                  break;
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
+   123   103x          return new Alternative($protocol, $endpoint[0], $endpoint[1], $maxAge);
    124             }
    125
+   126   121x      private static function digits(string $value): bool
    127             {
+   128   121x          return $value !== '' && strspn($value, '0123456789') === \strlen($value);
    129             }
    130
+   131   142x      private static function skipWhitespace(string $value, int &$position): void
    132             {
+   133   142x          $position += strspn($value, " \t", $position);
    134             }
    135
+   136   139x      private static function token(string $value, int &$position): ?string
    137             {
+   138   139x          $length = strspn($value, self::TOKEN, $position);
    139
+   140   139x          if ($length === 0) {
+   141     6x              return null;
    142                 }
    143
+   144   138x          $token = substr($value, $position, $length);
+   145   138x          $position += $length;
    146
+   147   138x          return $token;
    148             }
    149
+   150   138x      private static function equals(string $value, int &$position): bool
    151             {
+   152   138x          self::skipWhitespace($value, $position);
    153
+   154   138x          if (($value[$position] ?? '') !== '=') {
+   155     9x              return false;
    156                 }
    157
+   158   132x          ++$position;
+   159   132x          self::skipWhitespace($value, $position);
    160
+   161   132x          return true;
    162             }
    163
+   164   132x      private static function percentDecode(string $token): ?string
    165             {
+   166   132x          $decoded = '';
+   167   132x          $length = \strlen($token);
    168
+   169   132x          for ($index = 0; $index < $length; ++$index) {
+   170   132x              if ($token[$index] !== '%') {
+   171   132x                  $decoded .= $token[$index];
    172
+   173   132x                  continue;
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
+   186   129x          return $decoded;
    187             }
    188
+   189   132x      private static function quotedString(string $value, int &$position): ?string
    190             {
+   191   132x          if (($value[$position] ?? '') !== '"') {
+   192     5x              return null;
    193                 }
    194
+   195   131x          $length = \strlen($value);
+   196   131x          $decoded = '';
    197
+   198   131x          for ($index = $position + 1; $index < $length; ++$index) {
+   199   131x              $character = $value[$index];
    200
+   201   131x              if ($character === '"') {
+   202   126x                  $position = $index + 1;
    203
+   204   126x                  return $decoded;
    205                     }
    206
+   207   130x              if ($character === '\\') {
+   208     5x                  if (++$index >= $length) {
+   209     1x                      return null;
    210                         }
    211
+   212     4x                  $character = $value[$index];
    213                     }
    214
+   215   130x              $code = \ord($character[0]);
    216
+   217   130x              if (($code < 0x20 && $character !== "\t") || $code === 0x7f) {
+   218     3x                  return null;
    219                     }
    220
+   221   130x              $decoded .= $character;
    222                 }
    223
+   224     2x          return null;
    225             }
    226
    227             /** @return array{string, int}|null */
+   228   123x      private static function authority(string $authority): ?array
    229             {
+   230   123x          $colon = strrpos($authority, ':');
    231
+   232   123x          if ($colon === false) {
+   233     2x              return null;
    234                 }
    235
+   236   121x          $digits = substr($authority, $colon + 1);
    237
+   238   121x          if (!self::digits($digits) || \strlen($digits) > 5 || (int) $digits < 1 || (int) $digits > 65_535) {
+   239     6x              return null;
    240                 }
    241
+   242   116x          $host = substr($authority, 0, $colon);
    243
+   244   116x          if ($host !== '' && $host[0] === '[') {
+   245     6x              $address = substr($host, 1, -1);
    246
+   247     6x              return str_ends_with($host, ']') && \strlen((string) inet_pton($address)) === 16 ? [$address, (int) $digits] : null;
    248                 }
    249
+   250   111x          return strspn($host, self::REG_NAME) === \strlen($host) ? [$host, (int) $digits] : null;
    251             }
    252         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
