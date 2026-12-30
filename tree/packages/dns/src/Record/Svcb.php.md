[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Record](README.md) / `Svcb.php`

# `packages/dns/src/Record/Svcb.php`

**100.0%** of lines covered: 56 of 56.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/dns/src/Record/Svcb.php) at `ffb040d`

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
      5         namespace PsrComponents\Dns\Record;
      6
      7         use Override;
      8         use PsrComponents\Dns\Exceptions\InvalidOption;
      9         use PsrComponents\Dns\Internal\Fields;
     10         use PsrComponents\Dns\Internal\Names;
     11         use PsrComponents\Dns\Internal\Records;
     12         use PsrComponents\Dns\RecordInterface;
     13
     14         final readonly class Svcb implements RecordInterface
     15         {
     16             private const array ARGUMENTS = [1 => 'alpn', 2 => 'defaultAlpn', 3 => 'port', 4 => 'ipv4Hints', 5 => 'ech', 6 => 'ipv6Hints'];
     17
     18             /**
     19              * @internal
     20              *
     21              * @param list<string> $alpn
     22              * @param list<string> $ipv4Hints
     23              * @param list<string> $ipv6Hints
     24              * @param array<int, string> $params
     25              */
+    26    35x      public function __construct(
     27                 #[Override]
     28                 public string $name,
     29                 #[Override]
     30                 public int $type,
     31                 #[Override]
     32                 public int $ttl,
     33                 #[Override]
     34                 public string $data,
     35                 public int $priority,
     36                 public string $target,
     37                 public array $alpn,
     38                 public bool $defaultAlpn,
     39                 public ?int $port,
     40                 public array $ipv4Hints,
     41                 public array $ipv6Hints,
     42                 public ?string $ech,
     43                 public array $params,
+    44    35x      ) {}
     45
     46             /**
     47              * @param array<mixed> $alpn
     48              * @param list<string> $ipv4Hints
     49              * @param list<string> $ipv6Hints
     50              * @param array<mixed> $params
     51              */
+    52    33x      public static function of(
     53                 string $name,
     54                 int $priority,
     55                 string $target = '.',
     56                 array $alpn = [],
     57                 bool $defaultAlpn = true,
     58                 ?int $port = null,
     59                 array $ipv4Hints = [],
     60                 array $ipv6Hints = [],
     61                 ?string $ech = null,
     62                 array $params = [],
     63                 int $ttl = 300,
     64             ): self {
+    65    33x          return self::build($name, 64, $priority, $target, $alpn, $defaultAlpn, $port, $ipv4Hints, $ipv6Hints, $ech, $params, $ttl);
     66             }
     67
     68             /**
     69              * @param array<mixed> $alpn
     70              * @param list<string> $ipv4Hints
     71              * @param list<string> $ipv6Hints
     72              * @param array<mixed> $params
     73              */
+    74    12x      public static function https(
     75                 string $name,
     76                 int $priority,
     77                 string $target = '.',
     78                 array $alpn = [],
     79                 bool $defaultAlpn = true,
     80                 ?int $port = null,
     81                 array $ipv4Hints = [],
     82                 array $ipv6Hints = [],
     83                 ?string $ech = null,
     84                 array $params = [],
     85                 int $ttl = 300,
     86             ): self {
+    87    12x          return self::build($name, 65, $priority, $target, $alpn, $defaultAlpn, $port, $ipv4Hints, $ipv6Hints, $ech, $params, $ttl);
     88             }
     89
     90             /**
     91              * @param array<mixed> $alpn
     92              * @param list<string> $ipv4Hints
     93              * @param list<string> $ipv6Hints
     94              * @param array<mixed> $params
     95              */
+    96    44x      private static function build(string $name, int $type, int $priority, string $target, array $alpn, bool $defaultAlpn, ?int $port, array $ipv4Hints, array $ipv6Hints, ?string $ech, array $params, int $ttl): self
     97             {
+    98    44x          $target = Fields::name('target', $target);
+    99    43x          $data = pack('n', Fields::number('priority', $priority, 16)) . Names::wire($target);
+   100    42x          $ipv4 = array_map(static fn(string $hint): string => Fields::address('ipv4Hints', $hint, false, 'has'), $ipv4Hints);
+   101    41x          $ipv6 = array_map(static fn(string $hint): string => Fields::address('ipv6Hints', $hint, true, 'has'), $ipv6Hints);
    102
+   103    40x          $protocols = self::protocols($alpn);
    104
+   105    38x          $given = self::parameters($params);
    106
+   107    27x          $all = $given + array_filter(
+   108    27x              [
+   109    27x                  1 => $protocols === [] ? null : implode('', array_map(self::protocol(...), $protocols)),
+   110    27x                  2 => $defaultAlpn ? null : '',
+   111    27x                  3 => $port === null ? null : pack('n', Fields::number('port', $port, 16)),
+   112    27x                  4 => $ipv4 === [] ? null : implode('', $ipv4),
+   113    27x                  5 => $ech,
+   114    27x                  6 => $ipv6 === [] ? null : implode('', $ipv6),
+   115    27x              ],
+   116    27x              static fn(?string $value): bool => $value !== null,
+   117    27x          );
+   118    24x          ksort($all);
    119
+   120    24x          if (isset($all[0]) && ($all[0] === '' || \strlen($all[0]) % 2 !== 0)) {
+   121     2x              throw new InvalidOption('params', 'has a mandatory list, key 0, that is not whole keys');
    122                 }
    123
+   124    22x          if ($priority !== 0 && isset($all[0]) && !Records::listed($all[0], $all)) {
+   125     3x              throw new InvalidOption('params', 'has a mandatory list, key 0, that does not name keys the record has, each once and in increasing order');
    126                 }
    127
+   128    19x          if ($priority !== 0 && !$defaultAlpn && $alpn === []) {
+   129     1x              throw new InvalidOption('defaultAlpn', 'is false with no alpn beside it, which a record in service form needs');
    130                 }
    131
+   132    18x          foreach ($all as $key => $value) {
+   133    13x              $data .= pack('n2', $key, \strlen($value)) . $value;
    134                 }
    135
+   136    18x          if (\strlen($data) > 0xffff) {
+   137     2x              $sizes = array_map(strlen(...), $all);
+   138     2x              arsort($sizes);
    139
+   140     2x              throw new InvalidOption(self::ARGUMENTS[(int) array_key_first($sizes)] ?? 'params', 'makes the data longer than 65,535 bytes');
    141                 }
    142
+   143    16x          $text = static fn(string $address): string => (string) inet_ntop($address);
    144
+   145    16x          return new self(Fields::name('name', $name), $type, Fields::ttl($ttl), $data, $priority, $target, $protocols, $defaultAlpn, $port, array_map($text, $ipv4), array_map($text, $ipv6), $ech, $all);
    146             }
    147
    148             /**
    149              * @param array<mixed> $params
    150              * @return array<int, string>
    151              */
+   152    38x      private static function parameters(array $params): array
    153             {
+   154    38x          $given = [];
    155
+   156    38x          foreach ($params as $key => $value) {
+   157    22x              if (!\is_int($key)) {
+   158     1x                  throw new InvalidOption('params', 'has a key that is not an integer');
    159                     }
    160
+   161    21x              if (!\is_string($value)) {
+   162     2x                  throw new InvalidOption('params', \sprintf('has a value for key %d that is not a string', $key));
    163                     }
    164
+   165    19x              if (isset(self::ARGUMENTS[$key])) {
+   166     6x                  throw new InvalidOption('params', \sprintf('has key %d, which the %s argument sets', $key, self::ARGUMENTS[$key]));
    167                     }
    168
+   169    13x              if ($key < 0 || $key > 0xffff) {
+   170     2x                  throw new InvalidOption('params', \sprintf('has key %d, outside 0 to 65,535', $key));
    171                     }
    172
+   173    11x              $given[$key] = $value;
    174                 }
    175
+   176    27x          return $given;
    177             }
    178
    179             /**
    180              * @param array<mixed> $alpn
    181              * @return list<string>
    182              */
+   183    40x      private static function protocols(array $alpn): array
    184             {
+   185    40x          $protocols = [];
    186
+   187    40x          foreach ($alpn as $protocol) {
+   188     9x              if (!\is_string($protocol)) {
+   189     2x                  throw new InvalidOption('alpn', 'has a protocol that is not a string');
    190                     }
    191
+   192     8x              $protocols[] = $protocol;
    193                 }
    194
+   195    38x          return $protocols;
    196             }
    197
+   198     6x      private static function protocol(string $protocol): string
    199             {
+   200     6x          if ($protocol === '' || \strlen($protocol) > 255) {
+   201     2x              throw new InvalidOption('alpn', 'has a protocol that is empty or longer than 255 bytes');
    202                 }
    203
+   204     5x          return \chr(\strlen($protocol)) . $protocol;
    205             }
    206         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
