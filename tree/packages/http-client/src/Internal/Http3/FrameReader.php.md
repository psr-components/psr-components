[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http3](README.md) / `FrameReader.php`

# `packages/http-client/src/Internal/Http3/FrameReader.php`

**100.0%** of lines covered: 57 of 57.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c7ba8172daf529ca251b13a078ff06439fe92171/packages/http-client/src/Internal/Http3/FrameReader.php) at `c7ba817`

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
      5         namespace PsrComponents\Http\Client\Internal\Http3;
      6
      7         use PsrComponents\Http\Client\Internal\Quic\VarInt;
      8
      9         /**
     10          * @internal
     11          */
     12         final class FrameReader
     13         {
     14             private string $buffer = '';
     15
     16             private ?int $type = null;
     17
     18             private int $remaining = 0;
     19
     20             private bool $skipping = false;
     21
     22             private int $position = 0;
     23
+    24   291x      public function __construct(private readonly int $maxPayload) {}
     25
+    26   289x      public function push(string $bytes): void
     27             {
+    28   289x          if ($this->position > 0) {
+    29   234x              $this->buffer = substr($this->buffer, $this->position);
+    30   234x              $this->position = 0;
     31                 }
     32
+    33   289x          $this->buffer .= $bytes;
     34             }
     35
+    36   289x      public function next(): ?Frame
     37             {
+    38   289x          while (true) {
+    39   289x              $type = $this->type ?? $this->readHeader();
     40
+    41   285x              if ($type === null) {
+    42   284x                  return null;
     43                     }
     44
+    45   275x              if ($type === FrameType::DATA && $this->remaining === 0) {
+    46    10x                  $this->type = null;
     47
+    48    10x                  return new Frame(FrameType::DATA, '');
     49                     }
     50
+    51   274x              if ($this->skipping) {
+    52     8x                  $this->discard();
     53
+    54     8x                  if ($this->remaining > 0) {
+    55     4x                      return null;
     56                         }
     57
+    58     8x                  $this->type = null;
+    59     8x                  $this->skipping = false;
     60
+    61     8x                  continue;
     62                     }
     63
+    64   274x              if ($type === FrameType::DATA) {
+    65   185x                  return $this->takeData();
     66                     }
     67
+    68   272x              if (strlen($this->buffer) - $this->position < $this->remaining) {
+    69     4x                  return null;
     70                     }
     71
+    72   272x              $frame = new Frame($type, substr($this->buffer, $this->position, $this->remaining));
+    73   272x              $this->position += $this->remaining;
+    74   272x              $this->type = null;
+    75   272x              $this->remaining = 0;
     76
+    77   272x              return $frame;
     78                 }
     79             }
     80
+    81   213x      public function midFrame(): bool
     82             {
+    83   213x          return strlen($this->buffer) > $this->position || $this->type !== null;
     84             }
     85
+    86   289x      private function readHeader(): ?int
     87             {
+    88   289x          $offset = $this->position;
+    89   289x          $type = VarInt::read($this->buffer, $offset);
+    90   289x          $length = $type === null ? null : VarInt::read($this->buffer, $offset);
     91
+    92   289x          if ($type === null || $length === null) {
+    93   284x              return null;
     94                 }
     95
+    96   280x          if (FrameType::http2Only($type)) {
+    97     6x              throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('The server sent frame type 0x%x, which exists only in HTTP/2; HTTP/3 forbids it on every stream.', $type));
     98                 }
     99
+   100   276x          $known = FrameType::known($type);
    101
+   102   276x          if ($known && $type !== FrameType::DATA && $length > $this->maxPayload) {
+   103     3x              throw new ProtocolError(ErrorCode::ExcessiveLoad, sprintf('The server sent frame type 0x%x declaring %d bytes, above the %d-byte limit this client accepts; send smaller header sections.', $type, $length, $this->maxPayload));
    104                 }
    105
+   106   275x          $this->position = $offset;
+   107   275x          $this->type = $type;
+   108   275x          $this->skipping = !$known;
+   109   275x          $this->remaining = $length;
    110
+   111   275x          return $type;
    112             }
    113
+   114   185x      private function takeData(): ?Frame
    115             {
+   116   185x          $available = strlen($this->buffer) - $this->position;
    117
+   118   185x          if ($available === 0) {
+   119    11x              return null;
    120                 }
    121
+   122   185x          $length = min($available, $this->remaining);
+   123   185x          $piece = substr($this->buffer, $this->position, $length);
+   124   185x          $this->position += $length;
+   125   185x          $this->remaining -= $length;
    126
+   127   185x          if ($this->remaining === 0) {
+   128   185x              $this->type = null;
    129                 }
    130
+   131   185x          return new Frame(FrameType::DATA, $piece);
    132             }
    133
+   134     8x      private function discard(): void
    135             {
+   136     8x          $count = min(strlen($this->buffer) - $this->position, $this->remaining);
+   137     8x          $this->position += $count;
+   138     8x          $this->remaining -= $count;
    139             }
    140         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
