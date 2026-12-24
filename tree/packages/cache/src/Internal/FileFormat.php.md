[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [cache](../../README.md) / [src](../README.md) / [Internal](README.md) / `FileFormat.php`

# `packages/cache/src/Internal/FileFormat.php`

**100.0%** of lines covered: 39 of 39.

[View on GitHub](https://github.com/psr-components/psr-components/blob/d2f0bda566c09fb0f125d1bb2d480a216a6ca0da/packages/cache/src/Internal/FileFormat.php) at `d2f0bda`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Cache\Internal;
      6
      7         /**
      8          * @internal
      9          * @psalm-import-type Entry from Store
     10          */
     11         final class FileFormat
     12         {
     13             private const string ENTRY = "PSRC\x01";
     14
     15             private const string COUNTER = "PSRN\x01";
     16
     17             private const int HEADER = 25;
     18
     19             /**
     20              * @param Entry $entry
     21              */
+    22   157x      public static function encode(array $entry, string $key): string
     23             {
+    24   157x          $expiresAt = $entry[2] ?? null;
+    25   157x          $tags = $entry[4] ?? [];
+    26   157x          $bytes = self::ENTRY . pack('qeV', $expiresAt === null ? 0 : (int) round($expiresAt * 1_000_000.0), $entry[3] ?? 0.0, count($tags));
     27
+    28   157x          foreach ($tags as $tag => $version) {
+    29    23x              $tag = (string) $tag;
+    30    23x              $bytes .= pack('V', strlen($tag)) . $tag . pack('q', $version);
     31                 }
     32
+    33   157x          $bytes .= pack('V', strlen($key)) . $key;
     34
+    35   157x          return $bytes . (($entry[1] ?? false) && is_string($entry[0]) ? $entry[0] : serialize($entry[0]));
     36             }
     37
+    38    31x      public static function counter(int $value): string
     39             {
+    40    31x          return self::COUNTER . pack('q', $value);
     41             }
     42
     43             /**
     44              * @return Entry|int|null
     45              */
+    46   140x      public static function decode(string $bytes, ?string $key = null): array|int|null
     47             {
+    48   140x          $magic = substr($bytes, 0, 5);
     49
+    50   140x          if ($magic === self::COUNTER) {
+    51    27x              return strlen($bytes) === 13 ? self::int64($bytes, 5) : null;
     52                 }
     53
+    54   136x          $expiry = $magic === self::ENTRY ? self::int64($bytes, 5) : null;
+    55   136x          $delta = strlen($bytes) >= self::HEADER ? unpack('e', $bytes, 13) : false;
+    56   136x          $count = self::uint32($bytes, 21);
     57
+    58   136x          if ($expiry === null || $count === null || !is_float($delta[1] ?? null)) {
+    59     6x              return null;
     60                 }
     61
+    62   131x          $offset = self::HEADER;
+    63   131x          $tags = [];
     64
+    65   131x          for ($index = 0; $index < $count; ++$index) {
+    66    20x              $length = self::uint32($bytes, $offset) ?? -1;
+    67    20x              $tag = substr($bytes, $offset + 4, max(0, $length));
+    68    20x              $version = self::int64($bytes, $offset + 4 + $length);
     69
+    70    20x              if ($version === null || $length < 0 || strlen($tag) !== $length) {
+    71     1x                  return null;
     72                     }
     73
+    74    20x              $tags[$tag] = $version;
+    75    20x              $offset += 12 + $length;
     76                 }
     77
+    78   131x          $length = self::uint32($bytes, $offset) ?? -1;
+    79   131x          $stored = substr($bytes, $offset + 4, max(0, $length));
     80
+    81   131x          if ($length < 0 || strlen($stored) !== $length || ($key !== null && $stored !== $key)) {
+    82     4x              return null;
     83                 }
     84
+    85   130x          $payload = substr($bytes, $offset + 4 + $length);
     86
+    87   130x          return $payload === '' ? null : [$payload, true, $expiry === 0 ? null : (float) $expiry / 1_000_000.0, $delta[1], $tags];
     88             }
     89
+    90     4x      public static function expiry(string $bytes): ?float
     91             {
+    92     4x          $expiry = substr($bytes, 0, 5) === self::ENTRY ? self::int64($bytes, 5) : null;
     93
+    94     4x          return $expiry === null || $expiry === 0 ? null : $expiry / 1_000_000;
     95             }
     96
+    97   137x      private static function int64(string $bytes, int $offset): ?int
     98             {
+    99   137x          $value = strlen($bytes) >= $offset + 8 ? unpack('q', $bytes, $offset) : false;
    100
+   101   137x          return is_int($value[1] ?? null) ? $value[1] : null;
    102             }
    103
+   104   136x      private static function uint32(string $bytes, int $offset): ?int
    105             {
+   106   136x          $value = strlen($bytes) >= $offset + 4 ? unpack('V', $bytes, $offset) : false;
    107
+   108   136x          return is_int($value[1] ?? null) ? $value[1] : null;
    109             }
    110         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
