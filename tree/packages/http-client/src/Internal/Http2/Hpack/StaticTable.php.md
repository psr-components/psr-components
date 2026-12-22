[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Http2](../README.md) / [Hpack](README.md) / `StaticTable.php`

# `packages/http-client/src/Internal/Http2/Hpack/StaticTable.php`

**100.0%** of lines covered: 12 of 12.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/Http2/Hpack/StaticTable.php) at `9babd60`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Http2\Hpack;
      6
      7         /**
      8          * @internal
      9          */
     10         final class StaticTable
     11         {
     12             /** @var list<array{string, string}> */
     13             public const array ENTRIES = [
     14                 [':authority', ''],
     15                 [':method', 'GET'],
     16                 [':method', 'POST'],
     17                 [':path', '/'],
     18                 [':path', '/index.html'],
     19                 [':scheme', 'http'],
     20                 [':scheme', 'https'],
     21                 [':status', '200'],
     22                 [':status', '204'],
     23                 [':status', '206'],
     24                 [':status', '304'],
     25                 [':status', '400'],
     26                 [':status', '404'],
     27                 [':status', '500'],
     28                 ['accept-charset', ''],
     29                 ['accept-encoding', 'gzip, deflate'],
     30                 ['accept-language', ''],
     31                 ['accept-ranges', ''],
     32                 ['accept', ''],
     33                 ['access-control-allow-origin', ''],
     34                 ['age', ''],
     35                 ['allow', ''],
     36                 ['authorization', ''],
     37                 ['cache-control', ''],
     38                 ['content-disposition', ''],
     39                 ['content-encoding', ''],
     40                 ['content-language', ''],
     41                 ['content-length', ''],
     42                 ['content-location', ''],
     43                 ['content-range', ''],
     44                 ['content-type', ''],
     45                 ['cookie', ''],
     46                 ['date', ''],
     47                 ['etag', ''],
     48                 ['expect', ''],
     49                 ['expires', ''],
     50                 ['from', ''],
     51                 ['host', ''],
     52                 ['if-match', ''],
     53                 ['if-modified-since', ''],
     54                 ['if-none-match', ''],
     55                 ['if-range', ''],
     56                 ['if-unmodified-since', ''],
     57                 ['last-modified', ''],
     58                 ['link', ''],
     59                 ['location', ''],
     60                 ['max-forwards', ''],
     61                 ['proxy-authenticate', ''],
     62                 ['proxy-authorization', ''],
     63                 ['range', ''],
     64                 ['referer', ''],
     65                 ['refresh', ''],
     66                 ['retry-after', ''],
     67                 ['server', ''],
     68                 ['set-cookie', ''],
     69                 ['strict-transport-security', ''],
     70                 ['transfer-encoding', ''],
     71                 ['user-agent', ''],
     72                 ['vary', ''],
     73                 ['via', ''],
     74                 ['www-authenticate', ''],
     75             ];
     76
     77             /** @var array<string, int>|null */
     78             private static ?array $names = null;
     79
     80             /** @var array<string, int>|null */
     81             private static ?array $pairs = null;
     82
     83             /** @return array{int, bool} */
+    84   244x      public static function find(string $name, string $value): array
     85             {
+    86   244x          if (self::$names === null || self::$pairs === null) {
+    87     1x              $names = [];
+    88     1x              $pairs = [];
     89
+    90     1x              foreach (self::ENTRIES as $index => [$entryName, $entryValue]) {
+    91     1x                  $names[$entryName] ??= $index + 1;
+    92     1x                  $pairs[$entryName . "\0" . $entryValue] = $index + 1;
     93                     }
     94
+    95     1x              self::$names = $names;
+    96     1x              self::$pairs = $pairs;
     97                 }
     98
+    99   244x          $pair = self::$pairs[$name . "\0" . $value] ?? null;
    100
+   101   244x          if ($pair !== null) {
+   102   237x              return [$pair, true];
    103                 }
    104
+   105   240x          return [self::$names[$name] ?? 0, false];
    106             }
    107         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
