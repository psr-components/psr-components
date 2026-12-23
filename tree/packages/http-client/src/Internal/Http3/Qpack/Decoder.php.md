[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Http3](../README.md) / [Qpack](README.md) / `Decoder.php`

# `packages/http-client/src/Internal/Http3/Qpack/Decoder.php`

**100.0%** of lines covered: 33 of 33.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4a5ccf33526c5fcd42569773039d4b91c673ebe/packages/http-client/src/Internal/Http3/Qpack/Decoder.php) at `b4a5ccf`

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
+    21   421x      public function __construct(public int $maxSize = self::MAX_SIZE, public int $maxLines = self::MAX_LINES) {}
     22
     23             /** @return list<array{string, string}>|null */
+    24   382x      public function decode(string $section): ?array
     25             {
     26                 try {
+    27   382x              return $this->fields($section);
+    28    17x          } catch (EncodingError $error) {
+    29     9x              return $error->tooLong ? null : throw new ProtocolError(ErrorCode::QpackDecompressionFailed, $error->of('the QPACK field section'));
     30                 }
     31             }
     32
     33             /** @return list<array{string, string}>|null */
+    34   382x      private function fields(string $section): ?array
     35             {
+    36   382x          $offset = 0;
     37
+    38   382x          if (Primitives::readInteger($section, $offset, 8) !== 0) {
+    39     2x              throw self::failure('has a Required Insert Count above 0, but this client keeps no dynamic table');
     40                 }
     41
+    42   380x          Primitives::readInteger($section, $offset, 7);
     43
+    44   380x          $fields = [];
+    45   380x          $size = 0;
+    46   380x          $length = strlen($section);
     47
+    48   380x          while ($offset < $length) {
+    49   380x              $field = $this->line($section, $offset);
+    50   366x              $size += strlen($field[0]) + strlen($field[1]) + 32;
     51
+    52   366x              if ($size > $this->maxSize || count($fields) >= $this->maxLines) {
+    53     7x                  return null;
     54                     }
     55
+    56   366x              $fields[] = $field;
     57                 }
     58
+    59   366x          return $fields;
     60             }
     61
     62             /** @return array{string, string} */
+    63   380x      private function line(string $section, int &$offset): array
     64             {
+    65   380x          $byte = ord($section[$offset]);
     66
+    67   380x          if (($byte & 0x80) !== 0) {
+    68   290x              return self::entry(self::staticIndex($byte & 0x40, Primitives::readInteger($section, $offset, 6)));
     69                 }
     70
+    71   181x          if (($byte & 0x40) !== 0) {
+    72   131x              $name = self::entry(self::staticIndex($byte & 0x10, Primitives::readInteger($section, $offset, 4)))[0];
     73
+    74   129x              return [$name, Primitives::readString($section, $offset, $this->maxSize)];
     75                 }
     76
+    77    54x          if (($byte & 0x20) !== 0) {
+    78    52x              $name = Primitives::readString($section, $offset, $this->maxSize, 3);
     79
+    80    50x              return [$name, Primitives::readString($section, $offset, $this->maxSize)];
     81                 }
     82
+    83     3x          throw self::failure('has a post-base reference, but this client keeps no dynamic table');
     84             }
     85
+    86   368x      private static function staticIndex(int $static, int $index): int
     87             {
+    88   368x          if ($static === 0) {
+    89     2x              throw self::failure('refers to the dynamic table, which this client keeps empty');
     90                 }
     91
+    92   366x          return $index;
     93             }
     94
     95             /** @return array{string, string} */
+    96   366x      private static function entry(int $index): array
     97             {
+    98   366x          return StaticTable::ENTRIES[$index] ?? throw self::failure(sprintf('refers to static table index %d, past its %d entries', $index, count(StaticTable::ENTRIES)));
     99             }
    100
+   101     9x      private static function failure(string $fragment): ProtocolError
    102             {
+   103     9x          return new ProtocolError(ErrorCode::QpackDecompressionFailed, 'the QPACK field section ' . $fragment);
    104             }
    105         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
