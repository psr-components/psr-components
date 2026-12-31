[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Decoder.php`

# `packages/dns/src/Internal/Decoder.php`

**100.0%** of lines covered: 51 of 51.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/dns/src/Internal/Decoder.php) at `7d2aeea`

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
      7         use PsrComponents\Dns\RecordInterface;
      8
      9         /** @internal */
     10         final class Decoder
     11         {
     12             /** @return array{int, int, string, int}|null */
+    13   287x      public static function peek(string $bytes): ?array
     14             {
     15                 try {
+    16   287x              $header = self::header($bytes);
     17
+    18   285x              if ($header[3] !== 1) {
+    19    14x                  return null;
     20                     }
     21
+    22   280x              [$name, $type] = self::question($bytes);
+    23     9x          } catch (Malformed) {
+    24     9x              return null;
     25                 }
     26
+    27   274x          return [$header[1], $header[2], $name, $type];
     28             }
     29
+    30   397x      public static function message(string $bytes): Message
     31             {
+    32   397x          $header = self::header($bytes);
     33
+    34   395x          if ($header[3] > 1) {
+    35     5x              throw new Malformed('there is more than one question');
     36                 }
     37
+    38   391x          [$name, $type, $offset] = $header[3] === 1 ? self::question($bytes) : [null, 0, 12];
+    39   385x          $rcode = $header[2] & 0xf;
+    40   385x          $udpSize = null;
+    41   385x          $records = [[], [], []];
     42
+    43   385x          foreach ([$header[4], $header[5], $header[6]] as $section => $count) {
+    44   385x              while ($count-- > 0) {
+    45   380x                  if ($name !== null && ($bytes[$offset] ?? '') === "\xc0" && ($bytes[$offset + 1] ?? '') === "\x0c") {
+    46    27x                      $owner = $name;
+    47    27x                      $offset += 2;
     48                         } else {
+    49   361x                      [$owner, $offset] = Names::read($bytes, $offset);
     50                         }
     51
+    52   375x                  $fields = self::fields($bytes, $offset);
+    53   370x                  $offset += 10;
     54
+    55   370x                  if ($fields['type'] === 41) {
+    56   344x                      $udpSize = $fields['class'];
+    57   344x                      $rcode = ($header[2] & 0xf) | ($fields['ttl'] >> 24 << 4);
+    58   251x                  } elseif ($fields['class'] === 1) {
+    59   251x                      $records[$section][] = Records::at($owner, $fields['type'], $fields['ttl'] > 0x7fffffff ? 0 : $fields['ttl'], $bytes, $offset, $fields['length']);
     60                         }
     61
+    62   366x                  $offset += $fields['length'];
     63                     }
     64                 }
     65
+    66   368x          return new Message($header[1], $header[2], $rcode, $name, $type, $records[0], $records[1], $records[2], $udpSize);
     67             }
     68
+    69    38x      public static function record(string $bytes): RecordInterface
     70             {
+    71    38x          [$name, $offset] = Names::read($bytes, 0);
+    72    34x          $fields = self::fields($bytes, $offset);
     73
+    74    31x          if ($offset + 10 + $fields['length'] !== \strlen($bytes)) {
+    75     3x              throw new Malformed('bytes follow a record that should stand alone');
     76                 }
     77
+    78    30x          if ($fields['class'] !== 1) {
+    79     1x              throw new Malformed('a record is not of class IN');
     80                 }
     81
+    82    29x          return Records::from($name, $fields['type'], $fields['ttl'] > 0x7fffffff ? 0 : $fields['ttl'], substr($bytes, $offset + 10));
     83             }
     84
     85             /** @return array{1: int, 2: int, 3: int, 4: int, 5: int, 6: int} */
+    86   407x      private static function header(string $bytes): array
     87             {
     88                 /** @var array{1: int, 2: int, 3: int, 4: int, 5: int, 6: int}|false $header */
+    89   407x          $header = \strlen($bytes) < 12 ? false : unpack('n6', $bytes);
     90
+    91   407x          return $header === false ? throw new Malformed('the header is cut off') : $header;
     92             }
     93
     94             /** @return array{string, int, int} */
+    95   394x      private static function question(string $bytes): array
     96             {
+    97   394x          [$name, $offset] = Names::read($bytes, 12);
     98
     99                 /** @var array{type: int, class: int}|false $question */
+   100   389x          $question = $offset + 4 > \strlen($bytes) ? false : unpack('ntype/nclass', $bytes, $offset);
    101
+   102   389x          if ($question === false) {
+   103     6x              throw new Malformed('the question is cut off');
    104                 }
    105
+   106   385x          if ($question['class'] !== 1) {
+   107     2x              throw new Malformed('the question is not of class IN');
    108                 }
    109
+   110   383x          return [$name, $question['type'], $offset + 4];
    111             }
    112
    113             /** @return array{type: int, class: int, ttl: int, length: int} */
+   114   408x      private static function fields(string $bytes, int $offset): array
    115             {
    116                 /** @var array{type: int, class: int, ttl: int, length: int}|false $fields */
+   117   408x          $fields = $offset + 10 > \strlen($bytes) ? false : unpack('ntype/nclass/Nttl/nlength', $bytes, $offset);
    118
+   119   408x          if ($fields === false) {
+   120     6x              throw new Malformed('a record is cut off');
    121                 }
    122
+   123   404x          if ($offset + 10 + $fields['length'] > \strlen($bytes)) {
+   124     8x              throw new Malformed('the data of a record runs past the end of the message');
    125                 }
    126
+   127   400x          return $fields;
    128             }
    129         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
