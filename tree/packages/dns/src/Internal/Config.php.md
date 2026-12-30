[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Config.php`

# `packages/dns/src/Internal/Config.php`

**100.0%** of lines covered: 68 of 68.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/dns/src/Internal/Config.php) at `ffb040d`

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
      8         use PsrComponents\Dns\Exceptions\InvalidOption;
      9
     10         /** @internal */
     11         final readonly class Config
     12         {
     13             /**
     14              * @param non-empty-list<array{string, int}> $servers
     15              * @param list<string> $search
     16              */
+    17   521x      public function __construct(
     18                 public array $servers,
     19                 public array $search,
     20                 public int $ndots,
     21                 public float $timeout,
     22                 public int $attempts,
     23                 public bool $rotate,
+    24   521x      ) {}
     25
     26             /**
     27              * @param array<mixed> $servers
     28              * @param array<mixed> $search
     29              */
+    30   499x      public static function of(array $servers, array $search, int $ndots, float|int $serverTimeout, int $attempts, bool $rotate): self
     31             {
+    32   499x          $parsed = [];
     33
+    34   499x          foreach ($servers as $server) {
+    35   496x              if (! \is_string($server)) {
+    36     2x                  throw new InvalidOption('servers', 'has a member that is not a string; give each server as an address with an optional port');
     37                     }
     38
+    39   494x              $parsed[] = self::server($server);
     40                 }
     41
+    42   468x          if ($parsed === []) {
+    43     3x              throw new InvalidOption('servers', "is empty; give at least one server, or use Resolver::system() for the machine's own");
     44                 }
     45
+    46   465x          $names = [];
     47
+    48   465x          foreach ($search as $entry) {
+    49    81x              if (! \is_string($entry)) {
+    50     1x                  throw new InvalidOption('search', 'has a member that is not a string');
     51                     }
     52
     53                     try {
+    54    80x                  $names[] = Names::ascii($entry);
+    55     2x              } catch (InvalidName $e) {
+    56     2x                  throw new InvalidOption('search', \sprintf('has an entry that is no domain name (%s)', $e->getMessage()));
     57                     }
     58                 }
     59
+    60   462x          if ($ndots < 0 || $ndots > 15) {
+    61     3x              throw new InvalidOption('ndots', 'is not between 0 and 15');
     62                 }
     63
+    64   459x          self::bounded($serverTimeout, $attempts);
     65
+    66   448x          return new self($parsed, $names, $ndots, (float) $serverTimeout, $attempts, $rotate);
     67             }
     68
+    69   517x      public static function bounded(float|int|null $serverTimeout, ?int $attempts): void
     70             {
+    71   517x          if ($serverTimeout !== null && (! \is_finite($serverTimeout) || $serverTimeout <= 0 || $serverTimeout > 86_400)) {
+    72    14x              throw new InvalidOption('serverTimeout', 'is not a finite number of seconds above 0 and at most 86400');
     73                 }
     74
+    75   503x          if ($attempts !== null && $attempts < 1) {
+    76     3x              throw new InvalidOption('attempts', 'is below 1');
     77                 }
     78             }
     79
+    80   574x      public static function ip(string $address): bool
     81             {
+    82   574x          return self::packed($address) !== null;
     83             }
     84
+    85   688x      public static function packed(string $address): ?string
     86             {
+    87   688x          $cut = \strpos($address, '%');
+    88   688x          $text = $cut === false ? $address : \substr($address, 0, $cut);
     89
+    90   688x          if (\preg_match('/\A[0-9A-Fa-f:.]+\z/', $text) !== 1 || self::leadingZero($text)) {
+    91   110x              return null;
     92                 }
     93
+    94   665x          $binary = @\inet_pton($text);
     95
+    96   665x          if ($binary === false) {
+    97    23x              return null;
     98                 }
     99
+   100   664x          if ($cut === false) {
+   101   641x              return $binary;
    102                 }
    103
+   104    43x          $zone = \substr($address, $cut + 1);
    105
+   106    43x          return \strlen($binary) === 16 && self::zone($zone) ? $binary . '%' . $zone : null;
    107             }
    108
+   109   161x      public static function canonical(string $address): ?string
    110             {
+   111   161x          $packed = self::packed($address);
    112
+   113   161x          if ($packed === null) {
+   114   120x              return null;
    115                 }
    116
+   117    60x          $length = \strlen($packed) === 4 ? 4 : 16;
+   118    60x          $text = (string) \inet_ntop(\substr($packed, 0, $length));
    119
+   120    60x          return $text . \substr($packed, $length);
    121             }
    122
+   123    60x      public static function zoned(string $packed, int $index): string
    124             {
+   125    60x          $text = (string) \inet_ntop($packed);
    126
+   127    60x          return $index > 0 && \ord($packed[0]) === 0xFE && (\ord($packed[1]) & 0xC0) === 0x80 ? $text . '%' . $index : $text;
    128             }
    129
    130             /** @return array{string, int} */
+   131   494x      private static function server(string $text): array
    132             {
+   133   494x          if (\str_contains($text, '://')) {
+   134     2x              throw new InvalidOption('servers', \sprintf('has "%s", which carries a scheme; schemes are kept for a later release, so give an address with an optional port', Text::shown($text)));
    135                 }
    136
+   137   492x          $port = '53';
    138
+   139   492x          if (\str_starts_with($text, '[')) {
+   140    14x              $close = \strpos($text, ']');
    141
+   142    14x              if ($close === false) {
+   143     1x                  throw new InvalidOption('servers', \sprintf('has "%s", which has an unclosed bracket', Text::shown($text)));
    144                     }
    145
+   146    13x              $address = \substr($text, 1, $close - 1);
+   147    13x              $rest = \substr($text, $close + 1);
    148
+   149    13x              $port = $rest === '' ? '53' : ($rest[0] === ':' ? \substr($rest, 1) : $rest);
+   150   483x          } elseif (\substr_count($text, ':') === 1) {
+   151   340x              [$address, $port] = \explode(':', $text);
    152                 } else {
+   153   169x              $address = $text;
    154                 }
    155
+   156   491x          $cut = \strpos($address, '%');
    157
+   158   491x          if (self::leadingZero($cut === false ? $address : \substr($address, 0, $cut))) {
+   159     7x              throw new InvalidOption('servers', \sprintf('has "%s", which has a leading zero in an IPv4 octet; write each octet without one, as in 192.0.2.1', Text::shown($text)));
    160                 }
    161
+   162   484x          if ($cut !== false && $cut < \strlen($address) - 1 && ! self::zone(\substr($address, $cut + 1))) {
+   163     6x              throw new InvalidOption('servers', \sprintf('has "%s", whose zone is not 1 to 32 letters, digits, dots, underscores or hyphens; give the name of the interface, as in fe80::1%%eth0', Text::shown($text)));
    164                 }
    165
+   166   478x          if (! self::ip($address)) {
+   167     8x              throw new InvalidOption('servers', \sprintf('has "%s", which is not an IP address with an optional port', Text::shown($text)));
    168                 }
    169
+   170   470x          if (\preg_match('/^\d+$/', $port) !== 1 || (int) $port < 1 || (int) $port > 65_535) {
+   171     5x              throw new InvalidOption('servers', \sprintf('has "%s", whose port is not between 1 and 65535', Text::shown($text)));
    172                 }
    173
+   174   465x          return [$address, (int) $port];
    175             }
    176
+   177   688x      private static function leadingZero(string $text): bool
    178             {
+   179   688x          return \preg_match('/(?:\A|:)((?:[0-9]+\.){3}[0-9]+)\z/', $text, $dotted) === 1 && \preg_match('/(?:\A|\.)0[0-9]/', $dotted[1]) === 1;
    180             }
    181
+   182    47x      private static function zone(string $zone): bool
    183             {
+   184    47x          return \preg_match('/\A[A-Za-z0-9._-]{1,32}\z/', $zone) === 1;
    185             }
    186         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
