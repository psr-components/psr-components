[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http3](README.md) / `FrameReader.php`

# `packages/http-client/src/Internal/Http3/FrameReader.php`

**100.0%** of lines covered: 57 of 57.

[View on GitHub](https://github.com/psr-components/psr-components/blob/498f2cc857d4006fc2d07214ac7395068980c879/packages/http-client/src/Internal/Http3/FrameReader.php) at `498f2cc`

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
+    24   293x      public function __construct(private readonly int $maxPayload) {}
     25
+    26   291x      public function push(string $bytes): void
     27             {
+    28   291x          if ($this->position > 0) {
+    29   237x              $this->buffer = substr($this->buffer, $this->position);
+    30   237x              $this->position = 0;
     31                 }
     32
+    33   291x          $this->buffer .= $bytes;
     34             }
     35
+    36   291x      public function next(): ?Frame
     37             {
+    38   291x          while (true) {
+    39   291x              $type = $this->type ?? $this->readHeader();
     40
+    41   287x              if ($type === null) {
+    42   286x                  return null;
     43                     }
     44
+    45   278x              if ($type === FrameType::DATA && $this->remaining === 0) {
+    46    10x                  $this->type = null;
     47
+    48    10x                  return new Frame(FrameType::DATA, '');
     49                     }
     50
+    51   277x              if ($this->skipping) {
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
+    64   277x              if ($type === FrameType::DATA) {
+    65   185x                  return $this->takeData();
     66                     }
     67
+    68   275x              if (strlen($this->buffer) - $this->position < $this->remaining) {
+    69     4x                  return null;
     70                     }
     71
+    72   275x              $frame = new Frame($type, substr($this->buffer, $this->position, $this->remaining));
+    73   275x              $this->position += $this->remaining;
+    74   275x              $this->type = null;
+    75   275x              $this->remaining = 0;
     76
+    77   275x              return $frame;
     78                 }
     79             }
     80
+    81   215x      public function midFrame(): bool
     82             {
+    83   215x          return strlen($this->buffer) > $this->position || $this->type !== null;
     84             }
     85
+    86   291x      private function readHeader(): ?int
     87             {
+    88   291x          $offset = $this->position;
+    89   291x          $type = VarInt::read($this->buffer, $offset);
+    90   291x          $length = $type === null ? null : VarInt::read($this->buffer, $offset);
     91
+    92   291x          if ($type === null || $length === null) {
+    93   286x              return null;
     94                 }
     95
+    96   283x          if (FrameType::http2Only($type)) {
+    97     6x              throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('The server sent frame type 0x%x, which exists only in HTTP/2; HTTP/3 forbids it on every stream.', $type));
     98                 }
     99
+   100   279x          $known = FrameType::known($type);
    101
+   102   279x          if ($known && $type !== FrameType::DATA && $length > $this->maxPayload) {
+   103     3x              throw new ProtocolError(ErrorCode::ExcessiveLoad, sprintf('The server sent frame type 0x%x declaring %d bytes, above the %d-byte limit this client accepts; send smaller header sections.', $type, $length, $this->maxPayload));
    104                 }
    105
+   106   278x          $this->position = $offset;
+   107   278x          $this->type = $type;
+   108   278x          $this->skipping = !$known;
+   109   278x          $this->remaining = $length;
    110
+   111   278x          return $type;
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
