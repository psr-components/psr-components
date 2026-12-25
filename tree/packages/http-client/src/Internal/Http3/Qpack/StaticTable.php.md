[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Http3](../README.md) / [Qpack](README.md) / `StaticTable.php`

# `packages/http-client/src/Internal/Http3/Qpack/StaticTable.php`

**100.0%** of lines covered: 9 of 9.

[View on GitHub](https://github.com/psr-components/psr-components/blob/e0a16b11aeaeaf92954cc37583981416bd5b5799/packages/http-client/src/Internal/Http3/Qpack/StaticTable.php) at `e0a16b1`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | added | 100.0% | [#56 feat\(http-client\): HTTP/3 with Http3::Only](https://github.com/psr-components/psr-components/pull/56) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Http3\Qpack;
      6
      7         /**
      8          * @internal
      9          */
     10         final class StaticTable
     11         {
     12             /** @var list<array{string, string}> */
     13             public const array ENTRIES = [
     14                 [':authority', ''],
     15                 [':path', '/'],
     16                 ['age', '0'],
     17                 ['content-disposition', ''],
     18                 ['content-length', '0'],
     19                 ['cookie', ''],
     20                 ['date', ''],
     21                 ['etag', ''],
     22                 ['if-modified-since', ''],
     23                 ['if-none-match', ''],
     24                 ['last-modified', ''],
     25                 ['link', ''],
     26                 ['location', ''],
     27                 ['referer', ''],
     28                 ['set-cookie', ''],
     29                 [':method', 'CONNECT'],
     30                 [':method', 'DELETE'],
     31                 [':method', 'GET'],
     32                 [':method', 'HEAD'],
     33                 [':method', 'OPTIONS'],
     34                 [':method', 'POST'],
     35                 [':method', 'PUT'],
     36                 [':scheme', 'http'],
     37                 [':scheme', 'https'],
     38                 [':status', '103'],
     39                 [':status', '200'],
     40                 [':status', '304'],
     41                 [':status', '404'],
     42                 [':status', '503'],
     43                 ['accept', '*/*'],
     44                 ['accept', 'application/dns-message'],
     45                 ['accept-encoding', 'gzip, deflate, br'],
     46                 ['accept-ranges', 'bytes'],
     47                 ['access-control-allow-headers', 'cache-control'],
     48                 ['access-control-allow-headers', 'content-type'],
     49                 ['access-control-allow-origin', '*'],
     50                 ['cache-control', 'max-age=0'],
     51                 ['cache-control', 'max-age=2592000'],
     52                 ['cache-control', 'max-age=604800'],
     53                 ['cache-control', 'no-cache'],
     54                 ['cache-control', 'no-store'],
     55                 ['cache-control', 'public, max-age=31536000'],
     56                 ['content-encoding', 'br'],
     57                 ['content-encoding', 'gzip'],
     58                 ['content-type', 'application/dns-message'],
     59                 ['content-type', 'application/javascript'],
     60                 ['content-type', 'application/json'],
     61                 ['content-type', 'application/x-www-form-urlencoded'],
     62                 ['content-type', 'image/gif'],
     63                 ['content-type', 'image/jpeg'],
     64                 ['content-type', 'image/png'],
     65                 ['content-type', 'text/css'],
     66                 ['content-type', 'text/html; charset=utf-8'],
     67                 ['content-type', 'text/plain'],
     68                 ['content-type', 'text/plain;charset=utf-8'],
     69                 ['range', 'bytes=0-'],
     70                 ['strict-transport-security', 'max-age=31536000'],
     71                 ['strict-transport-security', 'max-age=31536000; includesubdomains'],
     72                 ['strict-transport-security', 'max-age=31536000; includesubdomains; preload'],
     73                 ['vary', 'accept-encoding'],
     74                 ['vary', 'origin'],
     75                 ['x-content-type-options', 'nosniff'],
     76                 ['x-xss-protection', '1; mode=block'],
     77                 [':status', '100'],
     78                 [':status', '204'],
     79                 [':status', '206'],
     80                 [':status', '302'],
     81                 [':status', '400'],
     82                 [':status', '403'],
     83                 [':status', '421'],
     84                 [':status', '425'],
     85                 [':status', '500'],
     86                 ['accept-language', ''],
     87                 ['access-control-allow-credentials', 'FALSE'],
     88                 ['access-control-allow-credentials', 'TRUE'],
     89                 ['access-control-allow-headers', '*'],
     90                 ['access-control-allow-methods', 'get'],
     91                 ['access-control-allow-methods', 'get, post, options'],
     92                 ['access-control-allow-methods', 'options'],
     93                 ['access-control-expose-headers', 'content-length'],
     94                 ['access-control-request-headers', 'content-type'],
     95                 ['access-control-request-method', 'get'],
     96                 ['access-control-request-method', 'post'],
     97                 ['alt-svc', 'clear'],
     98                 ['authorization', ''],
     99                 ['content-security-policy', "script-src 'none'; object-src 'none'; base-uri 'none'"],
    100                 ['early-data', '1'],
    101                 ['expect-ct', ''],
    102                 ['forwarded', ''],
    103                 ['if-range', ''],
    104                 ['origin', ''],
    105                 ['purpose', 'prefetch'],
    106                 ['server', ''],
    107                 ['timing-allow-origin', '*'],
    108                 ['upgrade-insecure-requests', '1'],
    109                 ['user-agent', ''],
    110                 ['x-forwarded-for', ''],
    111                 ['x-frame-options', 'deny'],
    112                 ['x-frame-options', 'sameorigin'],
    113             ];
    114
    115             /** @var array{exact: array<string, int>, names: array<string, int>}|null */
    116             private static ?array $lookup = null;
    117
+   118   410x      public static function index(string $name, string $value): ?int
    119             {
+   120   410x          return self::lookup()['exact'][$name . "\0" . $value] ?? null;
    121             }
    122
+   123   330x      public static function nameIndex(string $name): ?int
    124             {
+   125   330x          return self::lookup()['names'][$name] ?? null;
    126             }
    127
    128             /** @return array{exact: array<string, int>, names: array<string, int>} */
+   129   425x      private static function lookup(): array
    130             {
+   131   425x          if (self::$lookup === null) {
+   132     1x              $lookup = ['exact' => [], 'names' => []];
    133
+   134     1x              foreach (self::ENTRIES as $index => [$name, $value]) {
+   135     1x                  $lookup['exact'][$name . "\0" . $value] = $index;
+   136     1x                  $lookup['names'][$name] ??= $index;
    137                     }
    138
+   139     1x              self::$lookup = $lookup;
    140                 }
    141
+   142   425x          return self::$lookup;
    143             }
    144         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
