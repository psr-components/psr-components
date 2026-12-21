[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http1](README.md) / `ResponseParser.php`

# `packages/http-client/src/Internal/Http1/ResponseParser.php`

**100.0%** of lines covered: 40 of 40.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-client/src/Internal/Http1/ResponseParser.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Http1;
      6
      7         /**
      8          * @internal
      9          */
     10         final class ResponseParser
     11         {
     12             public const int MAX_HEAD = 65_536;
     13
     14             public const int MAX_FIELDS = 200;
     15
     16             private const string BARE = '/\r(?!\n)|(?<!\r)\n/';
     17
+    18   279x      public static function head(string &$buffer): ?ResponseHead
     19             {
+    20   279x          $end = strpos($buffer, "\r\n\r\n");
     21
+    22   279x          if ($end === false) {
+    23   227x              $scanned = str_ends_with($buffer, "\r") ? substr($buffer, 0, -1) : $buffer;
     24
+    25   227x              if (preg_match(self::BARE, $scanned) === 1) {
+    26     3x                  throw new Malformed('a line in the response head contains a bare CR or LF');
     27                     }
     28
+    29   226x              if (strlen($buffer) > self::MAX_HEAD) {
+    30     1x                  throw new Malformed(sprintf('the response head is larger than %d bytes', self::MAX_HEAD));
     31                     }
     32
+    33   226x              if (substr_count($buffer, "\r\n") > self::MAX_FIELDS + 1) {
+    34     1x                  throw new Malformed(sprintf('the response has more than %d header fields', self::MAX_FIELDS));
     35                     }
     36
+    37   225x              return null;
     38                 }
     39
+    40   274x          if ($end + 4 > self::MAX_HEAD) {
+    41     1x              throw new Malformed(sprintf('the response head is larger than %d bytes', self::MAX_HEAD));
     42                 }
     43
+    44   273x          $lines = explode("\r\n", substr($buffer, 0, $end));
     45
+    46   273x          if (preg_match(self::BARE, substr($buffer, 0, $end)) === 1) {
+    47     2x              throw new Malformed('a line in the response head contains a bare CR or LF');
     48                 }
     49
+    50   272x          if (count($lines) - 1 > self::MAX_FIELDS) {
+    51     1x              throw new Malformed(sprintf('the response has more than %d header fields', self::MAX_FIELDS));
     52                 }
     53
+    54   271x          $buffer = substr($buffer, $end + 4);
+    55   271x          $status = array_shift($lines);
     56
+    57   271x          if (preg_match('/^HTTP\/1\.([01]) (\d{3})(?: ([^\x00-\x08\x0a-\x1f\x7f]*))?$/D', $status, $match) !== 1) {
+    58     6x              throw new Malformed(sprintf('the status line "%s" is not HTTP/1.x', self::clip($status)));
     59                 }
     60
+    61   267x          $code = (int) $match[2];
     62
+    63   267x          if ($code < 100 || $code > 599) {
+    64     2x              throw new Malformed(sprintf('the status code %d is outside 100 to 599', $code));
     65                 }
     66
+    67   266x          $headers = [];
+    68   266x          $names = [];
     69
+    70   266x          foreach ($lines as $line) {
+    71   257x              [$field, $value] = self::field($line, 'header');
+    72   253x              $name = $names[strtolower($field)] ??= $field;
+    73   253x              $headers[$name][] = $value;
     74                 }
     75
+    76   261x          return new ResponseHead($code, $match[3] ?? '', '1.' . $match[1], $headers, $names);
     77             }
     78
     79             /** @return array{string, string} */
+    80   269x      public static function field(string $line, string $kind): array
     81             {
+    82   269x          if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t")) {
+    83     3x              throw new Malformed(sprintf('the response folds a %s over two lines, which HTTP/1.1 forbids', $kind));
     84                 }
     85
+    86   268x          if (preg_match('/^([!#$%&\'*+\-.^_`|~0-9A-Za-z]+):(.*)$/sD', $line, $field) !== 1) {
+    87     9x              throw new Malformed(sprintf('the %s line "%s" is not a valid field', $kind, self::clip($line)));
     88                 }
     89
+    90   260x          $value = trim($field[2], " \t");
     91
+    92   260x          if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value) === 1) {
+    93     5x              throw new Malformed(sprintf('the %s %s contains a control character', $kind, $field[1]));
     94                 }
     95
+    96   256x          return [$field[1], $value];
     97             }
     98
+    99    14x      private static function clip(string $line): string
    100             {
+   101    14x          return strlen($line) > 80 ? substr($line, 0, 80) . '...' : $line;
    102             }
    103         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
