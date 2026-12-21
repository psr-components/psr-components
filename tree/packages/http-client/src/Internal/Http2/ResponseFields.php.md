[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http2](README.md) / `ResponseFields.php`

# `packages/http-client/src/Internal/Http2/ResponseFields.php`

**100.0%** of lines covered: 33 of 33.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-client/src/Internal/Http2/ResponseFields.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Http2;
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
+    20   181x      public static function check(array $fields): array
     21             {
+    22   181x          $status = null;
+    23   181x          $regular = false;
+    24   181x          $headers = [];
     25
+    26   181x          foreach ($fields as [$name, $value]) {
+    27   181x              if (!str_starts_with($name, ':')) {
+    28    82x                  $regular = true;
+    29    82x                  self::field($name, $value);
+    30    73x                  $headers[] = [$name, $value];
     31
+    32    73x                  continue;
     33                     }
     34
+    35   181x              if ($regular) {
+    36     1x                  throw new Malformed(sprintf('the response has the pseudo-header %s after a regular field', $name));
     37                     }
     38
+    39   181x              if ($name !== ':status') {
+    40     1x                  throw new Malformed(sprintf('the response has the pseudo-header %s, which responses may not carry', $name));
     41                     }
     42
+    43   181x              if ($status !== null) {
+    44     1x                  throw new Malformed('the response has more than one :status pseudo-header');
     45                     }
     46
+    47   181x              if (preg_match('/^[1-5][0-9]{2}$/', $value) !== 1) {
+    48     1x                  throw new Malformed(sprintf('the response has the invalid status %s', $value));
     49                     }
     50
+    51   181x              $status = (int) $value;
     52                 }
     53
+    54   181x          if ($status === null) {
+    55     1x              throw new Malformed('the response has no :status pseudo-header');
     56                 }
     57
+    58   181x          if ($status === 101) {
+    59     1x              throw new Malformed('the server answered 101, which HTTP/2 does not allow');
     60                 }
     61
+    62   181x          return [$status, $headers];
     63             }
     64
     65             /** @param list<array{string, string}> $fields */
+    66     2x      public static function trailers(array $fields): void
     67             {
+    68     2x          foreach ($fields as [$name, $value]) {
+    69     2x              if (str_starts_with($name, ':')) {
+    70     1x                  throw new Malformed(sprintf('the response trailers carry the pseudo-header %s', $name));
     71                     }
     72
+    73     1x              self::field($name, $value);
     74                 }
     75             }
     76
+    77    82x      private static function field(string $name, string $value): void
     78             {
+    79    82x          if (preg_match('/^[!#$%&\'*+\-.^_`|~0-9a-z]+$/D', $name) !== 1) {
+    80     4x              throw new Malformed(sprintf('the response has the field name "%s", which is not a lower-case token', addcslashes($name, "\0..\37\177")));
     81                 }
     82
+    83    78x          if (in_array($name, self::CONNECTION_SPECIFIC, true)) {
+    84     1x              throw new Malformed(sprintf('the response has the connection-specific field %s, which HTTP/2 does not allow', $name));
     85                 }
     86
+    87    77x          if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]|^[ \t]|[ \t]$/D', $value) === 1) {
+    88     4x              throw new Malformed(sprintf('the response field %s has a value with a control character or surrounding whitespace', $name));
     89                 }
     90             }
     91         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
