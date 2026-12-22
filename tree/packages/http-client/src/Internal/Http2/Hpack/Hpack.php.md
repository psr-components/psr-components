[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Http2](../README.md) / [Hpack](README.md) / `Hpack.php`

# `packages/http-client/src/Internal/Http2/Hpack/Hpack.php`

**100.0%** of lines covered: 77 of 77.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/Http2/Hpack/Hpack.php) at `9babd60`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#56 feat\(http-client\): HTTP/3 with Http3::Only](https://github.com/psr-components/psr-components/pull/56) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Http2\Hpack;
      6
      7         use Override;
      8         use PsrComponents\Http\Client\Internal\Fields\EncodingError;
      9         use PsrComponents\Http\Client\Internal\Fields\Primitives;
     10         use PsrComponents\Http\Client\Internal\Http2\ErrorCode;
     11         use PsrComponents\Http\Client\Internal\Http2\ProtocolError;
     12         use PsrComponents\Http\Client\Internal\Redaction;
     13
     14         /**
     15          * @internal
     16          */
     17         final class Hpack implements HpackCodec
     18         {
     19             private const int ENCODER_TABLE_SIZE = 4096;
     20
     21             private const int REMEMBERED_NAMES = 256;
     22
     23             private readonly DynamicTable $decoderTable;
     24
     25             private readonly DynamicTable $encoderTable;
     26
     27             private int $encoderCapacity = self::ENCODER_TABLE_SIZE;
     28
     29             private ?int $pendingUpdate = null;
     30
     31             private ?int $smallestUpdate = null;
     32
     33             /** @var array<string, bool> */
     34             private array $sensitive = [];
     35
     36             /** @param list<string> $credentials */
+    37   272x      public function __construct(private readonly int $decoderTableSize = 4096, private readonly int $maxListSize = 65_536, private readonly array $credentials = [])
     38             {
+    39   272x          $this->decoderTable = new DynamicTable($decoderTableSize);
+    40   272x          $this->encoderTable = new DynamicTable(self::ENCODER_TABLE_SIZE);
     41             }
     42
     43             #[Override]
+    44   243x      public function encode(array $fields): string
     45             {
+    46   243x          $out = '';
     47
+    48   243x          if ($this->pendingUpdate !== null) {
+    49     3x              if ($this->smallestUpdate !== null && $this->smallestUpdate < $this->pendingUpdate) {
+    50     1x                  $out .= Primitives::integer($this->smallestUpdate, 5, 0x20);
     51                     }
     52
+    53     3x              $out .= Primitives::integer($this->pendingUpdate, 5, 0x20);
+    54     3x              $this->pendingUpdate = null;
+    55     3x              $this->smallestUpdate = null;
     56                 }
     57
+    58   243x          foreach ($fields as [$name, $value]) {
+    59   243x              $out .= $this->field($name, $value);
     60                 }
     61
+    62   243x          return $out;
     63             }
     64
     65             #[Override]
+    66   221x      public function decode(string $block): ?array
     67             {
     68                 try {
+    69   221x              return $this->fields($block);
+    70    15x          } catch (EncodingError $error) {
+    71     8x              throw new ProtocolError(ErrorCode::CompressionError, $error->of('the HPACK block'));
     72                 }
     73             }
     74
     75             /** @return list<array{string, string}>|null */
+    76   221x      private function fields(string $block): ?array
     77             {
+    78   221x          $fields = [];
+    79   221x          $size = 0;
+    80   221x          $offset = 0;
+    81   221x          $length = strlen($block);
     82
+    83   221x          while ($offset < $length) {
+    84   221x              $byte = ord($block[$offset]);
     85
+    86   221x              if (($byte & 0x80) !== 0) {
+    87   202x                  $field = $this->entry(Primitives::readInteger($block, $offset, 7));
+    88   141x              } elseif (($byte & 0x40) !== 0) {
+    89   136x                  $field = $this->literal($block, $offset, 6);
+    90   130x                  $this->decoderTable->add($field[0], $field[1]);
+    91    13x              } elseif (($byte & 0x20) !== 0) {
+    92     5x                  if ($fields !== [] || $size > 0) {
+    93     1x                      throw new ProtocolError(ErrorCode::CompressionError, 'the HPACK block has a table size update after its first field');
     94                         }
     95
+    96     4x                  $capacity = Primitives::readInteger($block, $offset, 5);
     97
+    98     4x                  if ($capacity > $this->decoderTableSize) {
+    99     1x                      throw new ProtocolError(ErrorCode::CompressionError, sprintf('the HPACK block sets the table size to %d, above the %d this client allows', $capacity, $this->decoderTableSize));
    100                         }
    101
+   102     3x                  $this->decoderTable->resize($capacity);
    103
+   104     3x                  continue;
    105                     } else {
+   106     9x                  $field = $this->literal($block, $offset, 4);
    107                     }
    108
+   109   208x              $size += strlen($field[0]) + strlen($field[1]) + 32;
    110
+   111   208x              if ($size <= $this->maxListSize) {
+   112   208x                  $fields[] = $field;
    113                     }
    114                 }
    115
+   116   207x          return $size > $this->maxListSize ? null : $fields;
    117             }
    118
    119             #[Override]
+   120     3x      public function resize(int $peerTableSize): void
    121             {
+   122     3x          $capacity = min($peerTableSize, self::ENCODER_TABLE_SIZE);
    123
+   124     3x          if ($capacity === $this->encoderCapacity) {
+   125     1x              return;
    126                 }
    127
+   128     3x          $this->encoderCapacity = $capacity;
+   129     3x          $this->encoderTable->resize($capacity);
+   130     3x          $this->pendingUpdate = $capacity;
+   131     3x          $this->smallestUpdate = min($this->smallestUpdate ?? $capacity, $capacity);
    132             }
    133
+   134   243x      private function field(string $name, string $value): string
    135             {
+   136   243x          [$static, $staticExact] = StaticTable::find($name, $value);
+   137   243x          $sensitive = $this->sensitive[$name] ?? $this->sensitivity($name);
    138
+   139   243x          if ($staticExact && !$sensitive) {
+   140   236x              return Primitives::integer($static, 7, 0x80);
    141                 }
    142
+   143   239x          if ($sensitive) {
+   144     9x              return $this->literalField($static, $name, $value, 4, 0x10);
    145                 }
    146
+   147   239x          [$dynamic, $dynamicExact] = $this->encoderTable->find($name, $value);
+   148   239x          $dynamicIndex = $dynamic > 0 ? $dynamic + count(StaticTable::ENTRIES) : 0;
    149
+   150   239x          if ($dynamicExact) {
+   151    63x              return Primitives::integer($dynamicIndex, 7, 0x80);
    152                 }
    153
+   154   239x          $nameIndex = $static > 0 ? $static : $dynamicIndex;
    155
+   156   239x          if (strlen($name) + strlen($value) + 32 > intdiv($this->encoderCapacity * 3, 4)) {
+   157     4x              return $this->literalField($nameIndex, $name, $value, 4, 0x00);
    158                 }
    159
+   160   239x          $encoded = $this->literalField($nameIndex, $name, $value, 6, 0x40);
+   161   239x          $this->encoderTable->add($name, $value);
    162
+   163   239x          return $encoded;
    164             }
    165
+   166   243x      private function sensitivity(string $name): bool
    167             {
+   168   243x          $sensitive = !str_starts_with($name, ':') && (Redaction::sensitive($name) || in_array($name, $this->credentials, true));
    169
+   170   243x          if (count($this->sensitive) < self::REMEMBERED_NAMES) {
+   171   243x              $this->sensitive[$name] = $sensitive;
    172                 }
    173
+   174   243x          return $sensitive;
    175             }
    176
+   177   239x      private function literalField(int $nameIndex, string $name, string $value, int $prefix, int $flags): string
    178             {
+   179   239x          $out = Primitives::integer($nameIndex, $prefix, $flags);
    180
+   181   239x          if ($nameIndex === 0) {
+   182    67x              $out .= Primitives::string($name);
    183                 }
    184
+   185   239x          return $out . Primitives::string($value);
    186             }
    187
    188             /** @return array{string, string} */
+   189   139x      private function literal(string $block, int &$offset, int $prefix): array
    190             {
+   191   139x          $index = Primitives::readInteger($block, $offset, $prefix);
+   192   139x          $name = $index === 0 ? Primitives::readString($block, $offset, $this->maxListSize) : $this->entry($index)[0];
    193
+   194   133x          return [$name, Primitives::readString($block, $offset, $this->maxListSize)];
    195             }
    196
    197             /** @return array{string, string} */
+   198   210x      private function entry(int $index): array
    199             {
+   200   210x          if ($index === 0) {
+   201     3x              throw new ProtocolError(ErrorCode::CompressionError, 'the HPACK block refers to index 0');
    202                 }
    203
+   204   208x          $static = count(StaticTable::ENTRIES);
    205
+   206   208x          return ($index <= $static ? StaticTable::ENTRIES[$index - 1] ?? null : $this->decoderTable->get($index - $static)) ?? throw new ProtocolError(ErrorCode::CompressionError, sprintf('the HPACK block refers to index %d, past the %d entries of its tables', $index, $static + $this->decoderTable->count()));
    207             }
    208         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
