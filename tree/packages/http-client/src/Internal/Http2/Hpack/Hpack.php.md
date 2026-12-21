[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Http2](../README.md) / [Hpack](README.md) / `Hpack.php`

# `packages/http-client/src/Internal/Http2/Hpack/Hpack.php`

**100.0%** of lines covered: 74 of 74.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-client/src/Internal/Http2/Hpack/Hpack.php) at `dafbbc2`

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
      7         use Override;
      8         use PsrComponents\Http\Client\Internal\Http2\ErrorCode;
      9         use PsrComponents\Http\Client\Internal\Http2\ProtocolError;
     10         use PsrComponents\Http\Client\Internal\Redaction;
     11
     12         /**
     13          * @internal
     14          */
     15         final class Hpack implements HpackCodec
     16         {
     17             private const int ENCODER_TABLE_SIZE = 4096;
     18
     19             private const int REMEMBERED_NAMES = 256;
     20
     21             private readonly DynamicTable $decoderTable;
     22
     23             private readonly DynamicTable $encoderTable;
     24
     25             private int $encoderCapacity = self::ENCODER_TABLE_SIZE;
     26
     27             private ?int $pendingUpdate = null;
     28
     29             private ?int $smallestUpdate = null;
     30
     31             /** @var array<string, bool> */
     32             private array $sensitive = [];
     33
     34             /** @param list<string> $credentials */
+    35   248x      public function __construct(private readonly int $decoderTableSize = 4096, private readonly int $maxListSize = 65_536, private readonly array $credentials = [])
     36             {
+    37   248x          $this->decoderTable = new DynamicTable($decoderTableSize);
+    38   248x          $this->encoderTable = new DynamicTable(self::ENCODER_TABLE_SIZE);
     39             }
     40
     41             #[Override]
+    42   227x      public function encode(array $fields): string
     43             {
+    44   227x          $out = '';
     45
+    46   227x          if ($this->pendingUpdate !== null) {
+    47     3x              if ($this->smallestUpdate !== null && $this->smallestUpdate < $this->pendingUpdate) {
+    48     1x                  $out .= Primitives::integer($this->smallestUpdate, 5, 0x20);
     49                     }
     50
+    51     3x              $out .= Primitives::integer($this->pendingUpdate, 5, 0x20);
+    52     3x              $this->pendingUpdate = null;
+    53     3x              $this->smallestUpdate = null;
     54                 }
     55
+    56   227x          foreach ($fields as [$name, $value]) {
+    57   227x              $out .= $this->field($name, $value);
     58                 }
     59
+    60   227x          return $out;
     61             }
     62
     63             #[Override]
+    64   200x      public function decode(string $block): ?array
     65             {
+    66   200x          $fields = [];
+    67   200x          $size = 0;
+    68   200x          $offset = 0;
+    69   200x          $length = strlen($block);
     70
+    71   200x          while ($offset < $length) {
+    72   200x              $byte = ord($block[$offset]);
     73
+    74   200x              if (($byte & 0x80) !== 0) {
+    75   186x                  $field = $this->entry(Primitives::readInteger($block, $offset, 7));
+    76   130x              } elseif (($byte & 0x40) !== 0) {
+    77   125x                  $field = $this->literal($block, $offset, 6);
+    78   123x                  $this->decoderTable->add($field[0], $field[1]);
+    79    13x              } elseif (($byte & 0x20) !== 0) {
+    80     5x                  if ($fields !== [] || $size > 0) {
+    81     1x                      throw new ProtocolError(ErrorCode::CompressionError, 'the HPACK block has a table size update after its first field');
     82                         }
     83
+    84     4x                  $capacity = Primitives::readInteger($block, $offset, 5);
     85
+    86     4x                  if ($capacity > $this->decoderTableSize) {
+    87     1x                      throw new ProtocolError(ErrorCode::CompressionError, sprintf('the HPACK block sets the table size to %d, above the %d this client allows', $capacity, $this->decoderTableSize));
     88                         }
     89
+    90     3x                  $this->decoderTable->resize($capacity);
     91
+    92     3x                  continue;
     93                     } else {
+    94     9x                  $field = $this->literal($block, $offset, 4);
     95                     }
     96
+    97   194x              $size += strlen($field[0]) + strlen($field[1]) + 32;
     98
+    99   194x              if ($size <= $this->maxListSize) {
+   100   194x                  $fields[] = $field;
    101                     }
    102                 }
    103
+   104   193x          return $size > $this->maxListSize ? null : $fields;
    105             }
    106
    107             #[Override]
+   108     3x      public function resize(int $peerTableSize): void
    109             {
+   110     3x          $capacity = min($peerTableSize, self::ENCODER_TABLE_SIZE);
    111
+   112     3x          if ($capacity === $this->encoderCapacity) {
+   113     1x              return;
    114                 }
    115
+   116     3x          $this->encoderCapacity = $capacity;
+   117     3x          $this->encoderTable->resize($capacity);
+   118     3x          $this->pendingUpdate = $capacity;
+   119     3x          $this->smallestUpdate = min($this->smallestUpdate ?? $capacity, $capacity);
    120             }
    121
+   122   227x      private function field(string $name, string $value): string
    123             {
+   124   227x          [$static, $staticExact] = StaticTable::find($name, $value);
+   125   227x          $sensitive = $this->sensitive[$name] ?? $this->sensitivity($name);
    126
+   127   227x          if ($staticExact && !$sensitive) {
+   128   220x              return Primitives::integer($static, 7, 0x80);
    129                 }
    130
+   131   225x          if ($sensitive) {
+   132     9x              return $this->literalField($static, $name, $value, 4, 0x10);
    133                 }
    134
+   135   225x          [$dynamic, $dynamicExact] = $this->encoderTable->find($name, $value);
+   136   225x          $dynamicIndex = $dynamic > 0 ? $dynamic + count(StaticTable::ENTRIES) : 0;
    137
+   138   225x          if ($dynamicExact) {
+   139    62x              return Primitives::integer($dynamicIndex, 7, 0x80);
    140                 }
    141
+   142   225x          $nameIndex = $static > 0 ? $static : $dynamicIndex;
    143
+   144   225x          if (strlen($name) + strlen($value) + 32 > intdiv($this->encoderCapacity * 3, 4)) {
+   145     4x              return $this->literalField($nameIndex, $name, $value, 4, 0x00);
    146                 }
    147
+   148   225x          $encoded = $this->literalField($nameIndex, $name, $value, 6, 0x40);
+   149   225x          $this->encoderTable->add($name, $value);
    150
+   151   225x          return $encoded;
    152             }
    153
+   154   227x      private function sensitivity(string $name): bool
    155             {
+   156   227x          $sensitive = !str_starts_with($name, ':') && (Redaction::sensitive($name) || in_array($name, $this->credentials, true));
    157
+   158   227x          if (count($this->sensitive) < self::REMEMBERED_NAMES) {
+   159   227x              $this->sensitive[$name] = $sensitive;
    160                 }
    161
+   162   227x          return $sensitive;
    163             }
    164
+   165   225x      private function literalField(int $nameIndex, string $name, string $value, int $prefix, int $flags): string
    166             {
+   167   225x          $out = Primitives::integer($nameIndex, $prefix, $flags);
    168
+   169   225x          if ($nameIndex === 0) {
+   170    60x              $out .= Primitives::string($name);
    171                 }
    172
+   173   225x          return $out . Primitives::string($value);
    174             }
    175
    176             /** @return array{string, string} */
+   177   128x      private function literal(string $block, int &$offset, int $prefix): array
    178             {
+   179   128x          $index = Primitives::readInteger($block, $offset, $prefix);
+   180   128x          $name = $index === 0 ? Primitives::readString($block, $offset, $this->maxListSize) : $this->entry($index)[0];
    181
+   182   126x          return [$name, Primitives::readString($block, $offset, $this->maxListSize)];
    183             }
    184
    185             /** @return array{string, string} */
+   186   196x      private function entry(int $index): array
    187             {
+   188   196x          if ($index === 0) {
+   189     3x              throw new ProtocolError(ErrorCode::CompressionError, 'the HPACK block refers to index 0');
    190                 }
    191
+   192   194x          $static = count(StaticTable::ENTRIES);
    193
+   194   194x          return ($index <= $static ? StaticTable::ENTRIES[$index - 1] ?? null : $this->decoderTable->get($index - $static)) ?? throw new ProtocolError(ErrorCode::CompressionError, sprintf('the HPACK block refers to index %d, past the %d entries of its tables', $index, $static + $this->decoderTable->count()));
    195             }
    196         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
