[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http3](README.md) / `FrameReader.php`

# `packages/http-client/src/Internal/Http3/FrameReader.php`

**100.0%** of lines covered: 57 of 57.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/http-client/src/Internal/Http3/FrameReader.php) at `ec97527`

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
+    24   238x      public function __construct(private readonly int $maxPayload) {}
     25
+    26   236x      public function push(string $bytes): void
     27             {
+    28   236x          if ($this->position > 0) {
+    29   188x              $this->buffer = substr($this->buffer, $this->position);
+    30   188x              $this->position = 0;
     31                 }
     32
+    33   236x          $this->buffer .= $bytes;
     34             }
     35
+    36   236x      public function next(): ?Frame
     37             {
+    38   236x          while (true) {
+    39   236x              $type = $this->type ?? $this->readHeader();
     40
+    41   232x              if ($type === null) {
+    42   231x                  return null;
     43                     }
     44
+    45   224x              if ($type === FrameType::DATA && $this->remaining === 0) {
+    46     3x                  $this->type = null;
     47
+    48     3x                  continue;
     49                     }
     50
+    51   224x              if ($this->skipping) {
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
+    64   224x              if ($type === FrameType::DATA) {
+    65   146x                  return $this->takeData();
     66                     }
     67
+    68   222x              if (strlen($this->buffer) - $this->position < $this->remaining) {
+    69     4x                  return null;
     70                     }
     71
+    72   222x              $frame = new Frame($type, substr($this->buffer, $this->position, $this->remaining));
+    73   222x              $this->position += $this->remaining;
+    74   222x              $this->type = null;
+    75   222x              $this->remaining = 0;
     76
+    77   222x              return $frame;
     78                 }
     79             }
     80
+    81   173x      public function midFrame(): bool
     82             {
+    83   173x          return strlen($this->buffer) > $this->position || $this->type !== null;
     84             }
     85
+    86   236x      private function readHeader(): ?int
     87             {
+    88   236x          $offset = $this->position;
+    89   236x          $type = VarInt::read($this->buffer, $offset);
+    90   236x          $length = $type === null ? null : VarInt::read($this->buffer, $offset);
     91
+    92   236x          if ($type === null || $length === null) {
+    93   231x              return null;
     94                 }
     95
+    96   229x          if (FrameType::http2Only($type)) {
+    97     6x              throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('The server sent frame type 0x%x, which exists only in HTTP/2; HTTP/3 forbids it on every stream.', $type));
     98                 }
     99
+   100   225x          $known = FrameType::known($type);
    101
+   102   225x          if ($known && $type !== FrameType::DATA && $length > $this->maxPayload) {
+   103     3x              throw new ProtocolError(ErrorCode::ExcessiveLoad, sprintf('The server sent frame type 0x%x declaring %d bytes, above the %d-byte limit this client accepts; send smaller header sections.', $type, $length, $this->maxPayload));
    104                 }
    105
+   106   224x          $this->position = $offset;
+   107   224x          $this->type = $type;
+   108   224x          $this->skipping = !$known;
+   109   224x          $this->remaining = $length;
    110
+   111   224x          return $type;
    112             }
    113
+   114   146x      private function takeData(): ?Frame
    115             {
+   116   146x          $available = strlen($this->buffer) - $this->position;
    117
+   118   146x          if ($available === 0) {
+   119     7x              return null;
    120                 }
    121
+   122   146x          $length = min($available, $this->remaining);
+   123   146x          $piece = substr($this->buffer, $this->position, $length);
+   124   146x          $this->position += $length;
+   125   146x          $this->remaining -= $length;
    126
+   127   146x          if ($this->remaining === 0) {
+   128   146x              $this->type = null;
    129                 }
    130
+   131   146x          return new Frame(FrameType::DATA, $piece);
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
