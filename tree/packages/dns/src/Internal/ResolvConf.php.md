[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `ResolvConf.php`

# `packages/dns/src/Internal/ResolvConf.php`

**100.0%** of lines covered: 52 of 52.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/dns/src/Internal/ResolvConf.php) at `ffb040d`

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
      7         use Psr\Clock\ClockInterface;
      8         use PsrComponents\Dns\Exceptions\InvalidName;
      9
     10         /** @internal */
     11         final class ResolvConf
     12         {
     13             /** @param array<string, string> $environment */
+    14    73x      public static function parse(string $text, array $environment, int $port, float|int|null $serverTimeout, ?int $attempts): Config
     15             {
+    16    73x          $servers = [];
+    17    73x          $search = [];
+    18    73x          $options = [];
     19
+    20    73x          foreach (\explode("\n", $text) as $line) {
+    21    73x              $words = self::words($line);
     22
+    23    73x              if ($words === [] || $words[0][0] === '#' || $words[0][0] === ';') {
+    24    73x                  continue;
     25                     }
     26
+    27    72x              $keyword = \array_shift($words);
     28
+    29    72x              if ($keyword === 'nameserver') {
+    30    66x                  if (isset($words[0]) && \count($servers) < 3 && Config::ip($words[0])) {
+    31    65x                      $servers[] = [$words[0], $port];
     32                         }
+    33    21x              } elseif ($keyword === 'search' || $keyword === 'domain') {
+    34     5x                  $search = $keyword === 'domain' ? \array_slice($words, 0, 1) : $words;
+    35    18x              } elseif ($keyword === 'options') {
+    36    18x                  \array_push($options, ...$words);
     37                     }
     38                 }
     39
+    40    73x          $localdomain = \trim($environment['LOCALDOMAIN'] ?? '');
     41
+    42    73x          if ($localdomain !== '') {
+    43     1x              $search = self::words($localdomain);
     44                 }
     45
+    46    73x          \array_push($options, ...self::words($environment['RES_OPTIONS'] ?? ''));
     47
+    48    73x          $ndots = 1;
+    49    73x          $timeout = 5.0;
+    50    73x          $tries = 2;
+    51    73x          $rotate = false;
     52
+    53    73x          foreach ($options as $option) {
+    54    18x              if ($option === 'rotate') {
+    55     3x                  $rotate = true;
+    56    18x              } elseif (\preg_match('/^(ndots|timeout|attempts):(\d{1,9})$/', $option, $match) === 1) {
+    57    18x                  $value = (int) $match[2];
     58
+    59    18x                  if ($match[1] === 'ndots') {
+    60     5x                      $ndots = \min($value, 15);
+    61    18x                  } elseif ($value >= 1 && $match[1] === 'timeout') {
+    62    18x                      $timeout = (float) \min($value, 30);
+    63    17x                  } elseif ($value >= 1) {
+    64    17x                      $tries = \min($value, 5);
     65                         }
     66                     }
     67                 }
     68
+    69    73x          return new Config(
+    70    73x              $servers === [] ? [['127.0.0.1', $port], ['::1', $port]] : $servers,
+    71    73x              self::names($search),
+    72    73x              $ndots,
+    73    73x              $serverTimeout === null ? $timeout : (float) $serverTimeout,
+    74    73x              $attempts ?? $tries,
+    75    73x              $rotate,
+    76    73x          );
     77             }
     78
     79             /** @return Watched<Config> */
+    80    54x      public static function watched(Platform $platform, float|int|null $serverTimeout, ?int $attempts, ClockInterface $clock): Watched
     81             {
+    82    54x          $environment = $platform->environment;
+    83    54x          $port = $platform->port;
     84
+    85    54x          return new Watched($platform->resolvConf, $clock, static fn(string $text): Config => self::parse($text, $environment, $port, $serverTimeout, $attempts));
     86             }
     87
     88             /** @return list<string> */
+    89    73x      private static function words(string $text): array
     90             {
+    91    73x          $words = \preg_split('/\s+/', \trim($text), -1, PREG_SPLIT_NO_EMPTY);
     92
+    93    73x          return $words === false ? [] : $words;
     94             }
     95
     96             /**
     97              * @param list<string> $entries
     98              * @return list<string>
     99              */
+   100    73x      private static function names(array $entries): array
    101             {
+   102    73x          $names = [];
    103
+   104    73x          foreach ($entries as $entry) {
    105                     try {
+   106     5x                  $names[] = Names::ascii($entry);
+   107     1x              } catch (InvalidName) {
    108                     }
    109                 }
    110
+   111    73x          return $names;
    112             }
    113         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
