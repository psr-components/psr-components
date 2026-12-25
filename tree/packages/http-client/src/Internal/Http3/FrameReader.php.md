[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http3](README.md) / `FrameReader.php`

# `packages/http-client/src/Internal/Http3/FrameReader.php`

**100.0%** of lines covered: 57 of 57.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c5a85479e03d7b4ac78bfb09d82f297372178c9f/packages/http-client/src/Internal/Http3/FrameReader.php) at `c5a8547`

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
+    24   269x      public function __construct(private readonly int $maxPayload) {}
     25
+    26   267x      public function push(string $bytes): void
     27             {
+    28   267x          if ($this->position > 0) {
+    29   213x              $this->buffer = substr($this->buffer, $this->position);
+    30   213x              $this->position = 0;
     31                 }
     32
+    33   267x          $this->buffer .= $bytes;
     34             }
     35
+    36   267x      public function next(): ?Frame
     37             {
+    38   267x          while (true) {
+    39   267x              $type = $this->type ?? $this->readHeader();
     40
+    41   263x              if ($type === null) {
+    42   262x                  return null;
     43                     }
     44
+    45   252x              if ($type === FrameType::DATA && $this->remaining === 0) {
+    46     3x                  $this->type = null;
     47
+    48     3x                  continue;
     49                     }
     50
+    51   252x              if ($this->skipping) {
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
+    64   252x              if ($type === FrameType::DATA) {
+    65   171x                  return $this->takeData();
     66                     }
     67
+    68   250x              if (strlen($this->buffer) - $this->position < $this->remaining) {
+    69     4x                  return null;
     70                     }
     71
+    72   250x              $frame = new Frame($type, substr($this->buffer, $this->position, $this->remaining));
+    73   250x              $this->position += $this->remaining;
+    74   250x              $this->type = null;
+    75   250x              $this->remaining = 0;
     76
+    77   250x              return $frame;
     78                 }
     79             }
     80
+    81   200x      public function midFrame(): bool
     82             {
+    83   200x          return strlen($this->buffer) > $this->position || $this->type !== null;
     84             }
     85
+    86   267x      private function readHeader(): ?int
     87             {
+    88   267x          $offset = $this->position;
+    89   267x          $type = VarInt::read($this->buffer, $offset);
+    90   267x          $length = $type === null ? null : VarInt::read($this->buffer, $offset);
     91
+    92   267x          if ($type === null || $length === null) {
+    93   262x              return null;
     94                 }
     95
+    96   257x          if (FrameType::http2Only($type)) {
+    97     6x              throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('The server sent frame type 0x%x, which exists only in HTTP/2; HTTP/3 forbids it on every stream.', $type));
     98                 }
     99
+   100   253x          $known = FrameType::known($type);
    101
+   102   253x          if ($known && $type !== FrameType::DATA && $length > $this->maxPayload) {
+   103     3x              throw new ProtocolError(ErrorCode::ExcessiveLoad, sprintf('The server sent frame type 0x%x declaring %d bytes, above the %d-byte limit this client accepts; send smaller header sections.', $type, $length, $this->maxPayload));
    104                 }
    105
+   106   252x          $this->position = $offset;
+   107   252x          $this->type = $type;
+   108   252x          $this->skipping = !$known;
+   109   252x          $this->remaining = $length;
    110
+   111   252x          return $type;
    112             }
    113
+   114   171x      private function takeData(): ?Frame
    115             {
+   116   171x          $available = strlen($this->buffer) - $this->position;
    117
+   118   171x          if ($available === 0) {
+   119    11x              return null;
    120                 }
    121
+   122   171x          $length = min($available, $this->remaining);
+   123   171x          $piece = substr($this->buffer, $this->position, $length);
+   124   171x          $this->position += $length;
+   125   171x          $this->remaining -= $length;
    126
+   127   171x          if ($this->remaining === 0) {
+   128   171x              $this->type = null;
    129                 }
    130
+   131   171x          return new Frame(FrameType::DATA, $piece);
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
