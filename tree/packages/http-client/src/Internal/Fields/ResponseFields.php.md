[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Fields](README.md) / `ResponseFields.php`

# `packages/http-client/src/Internal/Fields/ResponseFields.php`

**100.0%** of lines covered: 42 of 42.

[View on GitHub](https://github.com/psr-components/psr-components/blob/f73f301c6a9165a9123556eea4ac1898936cfd70/packages/http-client/src/Internal/Fields/ResponseFields.php) at `f73f301`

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
      5         namespace PsrComponents\Http\Client\Internal\Fields;
      6
      7         use PsrComponents\Http\Client\Internal\Http1\Malformed;
      8
      9         /**
     10          * @internal
     11          */
     12         final class ResponseFields
     13         {
     14             private const array CONNECTION_SPECIFIC = ['connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'upgrade'];
     15
     16             /**
     17              * @param list<array{string, string}> $fields
     18              * @return array{int, list<array{string, string}>}
     19              */
+    20   426x      public static function check(array $fields): array
     21             {
+    22   426x          $status = null;
+    23   426x          $regular = false;
+    24   426x          $headers = [];
     25
+    26   426x          foreach ($fields as [$name, $value]) {
+    27   426x              if (!str_starts_with($name, ':')) {
+    28   178x                  $regular = true;
+    29   178x                  self::field($name, $value);
+    30   167x                  $headers[] = [$name, $value];
     31
+    32   167x                  continue;
     33                     }
     34
+    35   426x              if ($regular) {
+    36     1x                  throw new Malformed(sprintf('the response has the pseudo-header %s after a regular field', $name));
     37                     }
     38
+    39   426x              if ($name !== ':status') {
+    40     1x                  throw new Malformed(sprintf('the response has the pseudo-header %s, which responses may not carry', $name));
     41                     }
     42
+    43   426x              if ($status !== null) {
+    44     1x                  throw new Malformed('the response has more than one :status pseudo-header');
     45                     }
     46
+    47   426x              if (preg_match('/^[1-5][0-9]{2}$/D', $value) !== 1) {
+    48     2x                  throw new Malformed(sprintf('the response has the invalid status %s', $value));
     49                     }
     50
+    51   425x              $status = (int) $value;
     52                 }
     53
+    54   424x          if ($status === null) {
+    55     1x              throw new Malformed('the response has no :status pseudo-header');
     56                 }
     57
+    58   424x          if ($status === 101) {
+    59     3x              throw new Malformed('the server answered 101, which HTTP/2 and HTTP/3 do not allow');
     60                 }
     61
+    62   423x          return [$status, $headers];
     63             }
     64
     65             /** @param list<array{string, string}> $fields */
+    66     7x      public static function trailers(array $fields): void
     67             {
+    68     7x          foreach ($fields as [$name, $value]) {
+    69     7x              if (str_starts_with($name, ':')) {
+    70     2x                  throw new Malformed(sprintf('the response trailers carry the pseudo-header %s', $name));
     71                     }
     72
+    73     5x              self::field($name, $value);
     74                 }
     75             }
     76
+    77   180x      private static function field(string $name, string $value): void
     78             {
+    79   180x          if (preg_match('/^[!#$%&\'*+\-.^_`|~0-9a-z]+$/D', $name) !== 1) {
+    80     5x              throw new Malformed(sprintf('the response has the field name "%s", which is not a lower-case token', addcslashes($name, "\0..\37\177")));
     81                 }
     82
+    83   175x          if (in_array($name, self::CONNECTION_SPECIFIC, true)) {
+    84     2x              throw new Malformed(sprintf('the response has the connection-specific field %s, which HTTP/2 and HTTP/3 do not allow', $name));
     85                 }
     86
+    87   173x          if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]|^[ \t]|[ \t]$/D', $value) === 1) {
+    88     4x              throw new Malformed(sprintf('the response field %s has a value with a control character or surrounding whitespace', $name));
     89                 }
     90             }
     91
     92             /** @param list<array{string, string}> $headers */
+    93   425x      public static function contentLength(array $headers): ?int
     94             {
+    95   425x          $values = [];
     96
+    97   425x          foreach ($headers as [$name, $value]) {
+    98   168x              if ($name === 'content-length') {
+    99    23x                  $values[] = $value;
    100                     }
    101                 }
    102
+   103   425x          if ($values === []) {
+   104   407x              return null;
    105                 }
    106
+   107    23x          if (count(array_unique($values)) !== 1 || preg_match('/^[0-9]{1,18}$/D', $values[0]) !== 1) {
+   108     5x              throw new Malformed(sprintf('the response has an invalid Content-Length: %s', implode(', ', $values)));
    109                 }
    110
+   111    18x          return (int) $values[0];
    112             }
    113         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
