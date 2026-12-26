[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Http3](../README.md) / [Qpack](README.md) / `Decoder.php`

# `packages/http-client/src/Internal/Http3/Qpack/Decoder.php`

**100.0%** of lines covered: 35 of 35.

[View on GitHub](https://github.com/psr-components/psr-components/blob/393411d837da80d38563b9da83da764e48798f13/packages/http-client/src/Internal/Http3/Qpack/Decoder.php) at `393411d`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-25 | no change | 100.0% | [#86 fix\(http-client\): keep numeric field names, and refuse four malformed inputs it accepted](https://github.com/psr-components/psr-components/pull/86) |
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
      7         use PsrComponents\Http\Client\Internal\Fields\EncodingError;
      8         use PsrComponents\Http\Client\Internal\Fields\Primitives;
      9         use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
     10         use PsrComponents\Http\Client\Internal\Http3\ProtocolError;
     11
     12         /**
     13          * @internal
     14          */
     15         final readonly class Decoder
     16         {
     17             public const int MAX_SIZE = 65_536;
     18
     19             public const int MAX_LINES = 200;
     20
+    21   471x      public function __construct(public int $maxSize = self::MAX_SIZE, public int $maxLines = self::MAX_LINES) {}
     22
     23             /** @return list<array{string, string}>|null */
+    24   425x      public function decode(string $section): ?array
     25             {
     26                 try {
+    27   425x              return $this->fields($section);
+    28    19x          } catch (EncodingError $error) {
+    29     9x              return $error->tooLong ? null : throw new ProtocolError(ErrorCode::QpackDecompressionFailed, $error->of('the QPACK field section'));
     30                 }
     31             }
     32
     33             /** @return list<array{string, string}>|null */
+    34   425x      private function fields(string $section): ?array
     35             {
+    36   425x          $offset = 0;
     37
+    38   425x          if (Primitives::readInteger($section, $offset, 8) !== 0) {
+    39     2x              throw self::failure('has a Required Insert Count above 0, but this client keeps no dynamic table');
     40                 }
     41
+    42   423x          if (isset($section[$offset]) && $section[$offset] >= "\x80") {
+    43     3x              throw self::failure('has a negative Base: its Sign bit is set with a Required Insert Count of 0');
     44                 }
     45
+    46   421x          Primitives::readInteger($section, $offset, 7);
     47
+    48   421x          $fields = [];
+    49   421x          $size = 0;
+    50   421x          $length = strlen($section);
     51
+    52   421x          while ($offset < $length) {
+    53   421x              $field = $this->line($section, $offset);
+    54   407x              $size += strlen($field[0]) + strlen($field[1]) + 32;
     55
+    56   407x              if ($size > $this->maxSize || count($fields) >= $this->maxLines) {
+    57     7x                  return null;
     58                     }
     59
+    60   407x              $fields[] = $field;
     61                 }
     62
+    63   407x          return $fields;
     64             }
     65
     66             /** @return array{string, string} */
+    67   421x      private function line(string $section, int &$offset): array
     68             {
+    69   421x          $byte = ord($section[$offset]);
     70
+    71   421x          if (($byte & 0x80) !== 0) {
+    72   331x              return self::entry(self::staticIndex($byte & 0x40, Primitives::readInteger($section, $offset, 6)));
     73                 }
     74
+    75   196x          if (($byte & 0x40) !== 0) {
+    76   140x              $name = self::entry(self::staticIndex($byte & 0x10, Primitives::readInteger($section, $offset, 4)))[0];
     77
+    78   138x              return [$name, Primitives::readString($section, $offset, $this->maxSize)];
     79                 }
     80
+    81    61x          if (($byte & 0x20) !== 0) {
+    82    59x              $name = Primitives::readString($section, $offset, $this->maxSize, 3);
     83
+    84    57x              return [$name, Primitives::readString($section, $offset, $this->maxSize)];
     85                 }
     86
+    87     2x          throw self::failure('has a post-base reference, but this client keeps no dynamic table');
     88             }
     89
+    90   409x      private static function staticIndex(int $static, int $index): int
     91             {
+    92   409x          if ($static === 0) {
+    93     2x              throw self::failure('refers to the dynamic table, which this client keeps empty');
     94                 }
     95
+    96   407x          return $index;
     97             }
     98
     99             /** @return array{string, string} */
+   100   407x      private static function entry(int $index): array
    101             {
+   102   407x          return StaticTable::ENTRIES[$index] ?? throw self::failure(sprintf('refers to static table index %d, past its %d entries', $index, count(StaticTable::ENTRIES)));
    103             }
    104
+   105    11x      private static function failure(string $fragment): ProtocolError
    106             {
+   107    11x          return new ProtocolError(ErrorCode::QpackDecompressionFailed, 'the QPACK field section ' . $fragment);
    108             }
    109         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
